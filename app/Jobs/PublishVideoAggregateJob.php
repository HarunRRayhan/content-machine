<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishVideoAction;
use App\Models\Video;
use App\Support\Postsyncer\PublishState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The parent continuation that finalizes a fanned-out video publish (D-16/D-17).
 *
 * It calls only PublishVideoAction::aggregate(), the sole writer of the final
 * publish_state, and carries no subject lease (video keeps its no-lease
 * asymmetry). ShouldBeUnique collapses the parent's delayed dispatch and every
 * settled child's re-dispatch into one effective aggregate, and the job waits
 * for all planned rows to reach a terminal state before emitting any outcome
 * (D-18).
 */
class PublishVideoAggregateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;

    // The parent's first continuation is delayed so the freshly dispatched
    // children get a head start before the first readiness check.
    public const INITIAL_DELAY_SECONDS = 30;

    public const RETRY_DELAY_SECONDS = 30;

    public const UNIQUE_FOR_SECONDS = 3600;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 40;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly Video $video,
        public readonly string $runToken,
        public readonly array $options = [],
        public readonly ?string $operationId = null,
    ) {
        $this->onConnection('postsyncer')->onQueue(
            (string) config('queue.connections.postsyncer.queue', 'postsyncer'),
        );
    }

    public function uniqueId(): string
    {
        return 'video:'.$this->video->getKey().':aggregate:'.$this->runToken;
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }

    public function handle(PublishVideoAction $action): void
    {
        $video = $this->video->fresh();

        // A duplicate delivery (a released copy plus a child re-dispatch) after
        // the run already finalized is a no-op, never a second finalize.
        if ($video === null || $video->publish_state !== 'running') {
            return;
        }

        $progress = $video->publish_progress;
        if (! is_array($progress)
            || ! PublishState::runTokenMatches($progress, $this->runToken)) {
            return;
        }

        $plannedGroups = $progress['planned_groups'] ?? [];
        $plannedGroups = is_array($plannedGroups) ? $plannedGroups : [];
        if ($plannedGroups !== []
            && ! PublishState::allGroupRowsSettled($video, $this->runToken, $plannedGroups)) {
            if ($this->job !== null) {
                $this->release(self::RETRY_DELAY_SECONDS);
            }

            return;
        }

        $action->aggregate(
            $video,
            $progress,
            $this->options,
            $this->runToken,
            $this->operationId,
            $this->job?->uuid(),
            $this->job?->attempts(),
        );
    }
}
