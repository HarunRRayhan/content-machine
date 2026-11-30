<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Models\Post;
use App\Support\Postsyncer\PublishWaitException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * One child job per planned publish group (D-16/D-20).
 *
 * It owns its own checkpoint row, lease token and run token. Its queue identity
 * is keyed by subject + slot + run token so sibling groups can run in parallel
 * without colliding. It never finalizes the subject: only the parent
 * orchestrator writes the final publish_state (D-17).
 */
class PublishPostGroupJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;

    public const LEASE_SECONDS = 1020;

    public const UNIQUE_FOR_SECONDS = self::LEASE_SECONDS;

    public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 20;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /**
     * Explicit defaults let a payload serialized before these fields existed
     * deserialize safely (legacy-job compatibility, D-04).
     */
    public ?string $operationId = null;

    public ?string $leaseToken = null;

    public function __construct(
        public readonly Post $post,
        public readonly PublishGroupData $group,
        ?string $operationId = null,
        ?string $leaseToken = null,
    ) {
        $this->operationId = $operationId ?? $group->operationId;
        $this->leaseToken = $leaseToken ?? $group->leaseToken;
        $this->onConnection('postsyncer')->onQueue(
            (string) config('queue.connections.postsyncer.queue', 'postsyncer'),
        );
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                $this->overlapKey(),
                60,
                self::OVERLAP_EXPIRES_AFTER_SECONDS,
            ))->shared(),
        ];
    }

    public function uniqueId(): string
    {
        return $this->overlapKey();
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }

    public function handle(PublishPostAction $action): void
    {
        $post = $this->post->fresh();

        if ($post === null) {
            return;
        }

        try {
            // The DTO is the only payload crossing into the Action: no raw
            // array is ever handed to handleGroup().
            $action->handleGroup(
                $post,
                $this->group,
                $this->job?->uuid(),
                $this->job?->attempts(),
            );
        } catch (PublishWaitException $exception) {
            // D-08/D-10/D-14: re-release the SAME child with the provider
            // delay. The authoritative poll counter lives on this group's row.
            $this->release($exception->delaySeconds);
        }
    }

    private function overlapKey(): string
    {
        return 'post:'.$this->post->getKey()
            .':group:'.$this->group->slot
            .':run:'.$this->group->runToken;
    }
}
