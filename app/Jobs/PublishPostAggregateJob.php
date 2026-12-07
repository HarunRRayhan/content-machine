<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Models\Post;
use App\Support\Postsyncer\PublishState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The parent continuation that finalizes a fanned-out post publish (D-16/D-17).
 *
 * It never publishes anything itself: it calls only PublishPostAction::aggregate(),
 * the sole writer of the final publish_state. One job per subject + run token is
 * allowed in the queue (ShouldBeUnique), so an initial delayed dispatch from the
 * parent and one re-dispatch from each settled child collapse into a single
 * effective aggregate. While any planned group row is still non-terminal the job
 * re-releases itself; it never emits a premature outcome (D-18).
 */
class PublishPostAggregateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;

    // The parent's first continuation is delayed so the freshly dispatched
    // children get a head start before the first readiness check.
    public const INITIAL_DELAY_SECONDS = 30;

    public const RETRY_DELAY_SECONDS = 30;

    public const UNIQUE_FOR_SECONDS = 3600;

    public int $timeout = self::TIMEOUT_SECONDS;

    // A bounded self-loop: each bounded-wait poll is 30s and the cap is 12, so
    // 40 releases cover the children's whole wait budget plus dispatch lag.
    public int $tries = 40;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly Post $post,
        public readonly string $runToken,
        public readonly array $options = [],
        public readonly ?string $operationId = null,
        public readonly ?string $leaseId = null,
    ) {
        $this->onConnection('postsyncer')->onQueue(
            (string) config('queue.connections.postsyncer.queue', 'postsyncer'),
        );
    }

    public function uniqueId(): string
    {
        return 'post:'.$this->post->getKey().':aggregate:'.$this->runToken;
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }

    public function handle(PublishPostAction $action): void
    {
        $post = $this->post->fresh();

        // A duplicate delivery (a released copy plus a child re-dispatch) after
        // the run already finalized is a no-op, never a second finalize.
        if ($post === null || $post->publish_state !== 'running') {
            return;
        }

        $progress = $post->publish_progress;
        if (! is_array($progress)
            || ! PublishState::runTokenMatches($progress, $this->runToken)) {
            return;
        }

        // The parent is the sole final writer: no aggregate event is emitted
        // while a sibling is still queued/running (D-17/D-18).
        $plannedGroups = $progress['planned_groups'] ?? [];
        $plannedGroups = is_array($plannedGroups) ? $plannedGroups : [];
        if ($plannedGroups !== []
            && ! PublishState::allGroupRowsSettled($post, $this->runToken, $plannedGroups)) {
            if ($this->job !== null) {
                $this->release(self::RETRY_DELAY_SECONDS);
            }

            return;
        }

        $action->aggregate(
            $post,
            $progress,
            $this->options,
            $this->runToken,
            $this->leaseId,
            $this->operationId,
            $this->job?->uuid(),
            $this->job?->attempts(),
        );
    }
}
