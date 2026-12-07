<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishVideoAction;
use App\Data\Observability\PublishEventData;
use App\Data\Postsyncer\PublishGroupData;
use App\Models\Video;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PublishState;
use App\Support\Postsyncer\PublishWaitException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * One child job per planned video publish group (D-16/D-20).
 *
 * It owns its own checkpoint row, row lease token and run token. Its queue
 * identity is keyed by video + slot + run token so sibling groups can run in
 * parallel without colliding. It never finalizes the subject: only the parent
 * orchestrator writes the final publish_state (D-17). Video keeps its
 * no-subject-lease asymmetry — no subject lease column is ever written.
 */
class PublishVideoGroupJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;

    public const UNIQUE_FOR_SECONDS = 3600;

    public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;

    public int $timeout = self::TIMEOUT_SECONDS;

    // D-10: the application's 12-poll cap governs. The backoff array stays
    // byte-unchanged for compatibility but is never used as the poll schedule.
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
        public readonly Video $video,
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

    public function handle(PublishVideoAction $action): void
    {
        $video = $this->video->fresh();

        if ($video === null) {
            return;
        }

        try {
            // The DTO is the only payload crossing into the Action: no raw
            // array is ever handed to handleGroup().
            $action->handleGroup(
                $video,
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

    /**
     * D-17/D-18/WR-02: a child that exhausted its retries records the failure on
     * ITS OWN row only and emits one correlated outcome event. It never writes
     * the subject's publish_state (the parent stays the sole final writer) and
     * never reconciles automatically.
     */
    public function failed(?Throwable $exception): void
    {
        $reason = $exception === null ? 'unknown' : class_basename($exception);

        $recorded = PublishState::failGroupCheckpoint(
            $this->video,
            $this->group->slot,
            $this->group->sequence,
            $this->group->provider,
            $this->group->runToken,
            $this->group->leaseToken,
            'group_failed:'.$reason,
        );

        if (! $recorded) {
            return;
        }

        app(PublishEventRecorder::class)->record(new PublishEventData(
            workspaceId: (int) $this->video->workspace_id,
            publishableType: $this->video::class,
            publishableId: (int) $this->video->getKey(),
            stage: 'outcome',
            jobId: $this->job?->uuid(),
            operationId: $this->operationId,
            runToken: $this->group->runToken,
            groupKey: $this->group->groupKey,
            provider: 'postsyncer',
            payload: [
                'outcome' => 'group_failed',
                'slot' => $this->group->slot,
                'reason' => $reason,
            ],
        ));

        if ($exception !== null) {
            report($exception);
        }
    }

    private function overlapKey(): string
    {
        return 'video:'.$this->video->getKey()
            .':group:'.$this->group->slot
            .':run:'.$this->group->runToken;
    }
}
