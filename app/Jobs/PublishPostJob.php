<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Observability\PublishEventData;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\TelegramPostRequest;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PublishWaitException;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PublishPostJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;

    public const LEASE_SECONDS = 1020;

    // Keep the unique lock through the durable recovery boundary. A shorter
    // lock lets a second copy enter the queue while the first worker still
    // owns the publish lease.
    public const UNIQUE_FOR_SECONDS = self::LEASE_SECONDS;

    public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;

    public int $timeout = self::TIMEOUT_SECONDS;

    // The application poll cap (12 × 30s) governs the bounded wait, so the
    // framework must not kill the job with its old 3-attempt ceiling (D-10).
    public int $tries = 20;

    /**
     * @var list<int>
     */
    // Retained byte-for-byte for serialized-job compatibility. Never used as a
    // poll schedule: waits are same-job releases with a provider delay (D-10).
    public array $backoff = [10, 60, 300];

    /**
     * These fields were added after publish jobs could already be persisted in
     * the queue. Explicit defaults let old serialized jobs deserialize safely.
     */
    public ?string $operationId = null;

    public ?string $leaseId = null;

    /**
     * Opt-in fan-out (D-16/D-04): new enqueues set this explicitly, while jobs
     * already serialized on the queue deserialize with the default false and
     * keep their legacy synchronous path.
     */
    public bool $fanOut = false;

    /**
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool, telegram_request_id?: int}  $options
     */
    public function __construct(
        public readonly Post $post,
        public readonly array $options = [],
        public readonly ?string $runToken = null,
        ?string $operationId = null,
        ?string $leaseId = null,
        bool $fanOut = false,
    ) {
        $this->fanOut = $fanOut;
        $this->operationId = $operationId;
        $this->leaseId = $leaseId;
        // Post covers live on the scratchpad uploads volume, mounted only on
        // cm-web. cm-worker's default queue cannot see those files, so
        // MediaUrlResolver skipped attachments and published text-only (P-57).
        // Run on a queue that only the dedicated PostSyncer worker consumes.
        $this->onConnection('postsyncer')->onQueue(
            (string) config('queue.connections.postsyncer.queue', 'postsyncer'),
        );
    }

    private ?string $effectiveRunToken = null;

    /**
     * Keep a duplicate dispatch or a visibility-timeout redelivery from
     * running beside the original publish attempt.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'postsyncer:post:'.$this->post->getKey(),
                60,
                self::OVERLAP_EXPIRES_AFTER_SECONDS,
            ))->shared(),
        ];
    }

    public function uniqueId(): string
    {
        return 'post:'.$this->post->getKey().':run:'.($this->runTokenOrNull() ?? 'legacy');
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }

    public function failed(?Throwable $exception): void
    {
        /** @var array{workspaceId: int, publishableId: int, runToken: ?string, operationId: ?string, durationMs: ?int}|null $terminalContext */
        $terminalContext = null;

        $recorded = DB::transaction(function () use ($exception, &$terminalContext): bool {
            $post = Post::query()
                ->whereKey($this->post->getKey())
                ->lockForUpdate()
                ->first();

            $runToken = $this->effectiveRunTokenOrNull() ?? $this->runTokenOrNull();

            if ($post === null
                || $post->publish_state === 'succeeded'
                || ($this->leaseId === null && $post->publish_lease_id !== null)
                || ($this->leaseId === null && ! $this->isCurrentRun($post, $runToken))) {
                return false;
            }

            $progress = $post->publish_progress;

            // A split post handed over to SocialReins is no longer this job's to fail: the
            // SocialReins half owns the publish state and the Telegram request.
            if (is_array($progress) && ($progress['driver'] ?? null) === SocialreinsConfig::DRIVER) {
                return false;
            }

            if ($this->operationId !== null
                && (! is_array($progress) || ($progress['operation_id'] ?? null) !== $this->operationId)
            ) {
                return false;
            }

            if ($this->leaseId !== null && $post->publish_lease_id !== $this->leaseId) {
                return false;
            }

            // Capture the claim before forceFill() clears it below: the terminal
            // event's duration is measured from the durable lease claim.
            $claimedAt = $post->publish_claimed_at;
            if ($this->leaseId !== null
                && ($claimedAt === null
                    || $claimedAt->isBefore(now()->subSeconds(self::LEASE_SECONDS)))) {
                return false;
            }

            $unknownOutcome = false;
            if (is_array($progress)) {
                $current = $progress['current'] ?? null;
                $unknownOutcome = ($progress['state'] ?? null) === 'uncertain'
                    || ($current !== null
                        && (! is_array($current) || ($current['phase'] ?? null) !== 'retryable'));
                $progress['state'] = $unknownOutcome ? 'uncertain' : 'failed';
            }

            $error = $exception?->getMessage()
                ?? 'The PostSyncer publish job failed.';
            if ($unknownOutcome) {
                $error = 'PostSyncer create outcome is uncertain. Reconcile PostSyncer before retrying. '
                    .$error;
            }

            $post->forceFill([
                'publish_state' => 'failed',
                'publish_error' => $error,
                'publish_progress' => $progress,
                'publish_claimed_at' => null,
                'publish_lease_id' => null,
            ])->save();

            /** @var mixed $requestId */
            $requestId = $this->options['telegram_request_id'] ?? null;
            if (is_int($requestId) || (is_string($requestId) && ctype_digit($requestId))) {
                TelegramPostRequest::query()
                    ->whereKey((int) $requestId)
                    ->where('post_id', $post->id)
                    ->whereIn('state', [
                        TelegramPostRequest::APPROVED,
                        TelegramPostRequest::FAILED,
                    ])
                    ->update([
                        'state' => TelegramPostRequest::FAILED,
                        'error_message' => $error,
                    ]);
            }

            $rawOperationId = $this->operationId
                ?? (is_array($progress) ? ($progress['operation_id'] ?? null) : null);

            // Everything the terminal row needs is captured from the locked,
            // owned post. Only set on the owned path — every early return above
            // leaves $terminalContext null, so no terminal event is emitted.
            $terminalContext = [
                'workspaceId' => (int) $post->workspace_id,
                'publishableId' => (int) $post->getKey(),
                'runToken' => $runToken,
                'operationId' => is_string($rawOperationId) && $rawOperationId !== ''
                    ? $rawOperationId
                    : null,
                'durationMs' => $claimedAt !== null
                    ? (int) abs($claimedAt->diffInMilliseconds(now()))
                    : null,
            ];

            return true;
        });

        // D-07: observe only AFTER the ownership transaction committed. This is
        // the one place that knows every retry was exhausted; stale, skipped
        // and SocialReins-handoff runs returned false and emit nothing (WR-03).
        if ($recorded && $terminalContext !== null) {
            $this->recordTerminalFailure($terminalContext);
        }

        if ($recorded && $exception !== null) {
            report($exception);
        }
    }

    public function handle(PublishPostAction $action): void
    {
        $post = $this->post->fresh();
        $runToken = $this->runTokenOrNull() ?? $this->effectiveRunTokenOrNull();

        if ($runToken === null && $post !== null) {
            $storedToken = is_array($post->publish_progress)
                ? ($post->publish_progress['run_token'] ?? null)
                : null;
            $runToken = is_string($storedToken) && trim($storedToken) !== ''
                ? $storedToken
                : null;
        }

        if ($post !== null && ! $this->isCurrentRun($post, $runToken)) {
            return;
        }

        $runToken ??= (string) Str::uuid();
        $this->effectiveRunToken = $runToken;

        // Publish-event correlation (OBS-01). Null when this job instance was
        // constructed/handled outside a queue worker (direct tests, sync
        // dispatch fallbacks) — events stay queryable via operation/run ids.
        $jobId = $this->job?->uuid();
        $attempt = $this->job?->attempts();

        try {
            if ($this->fanOut) {
                // Opt-in per-group fan-out (D-16). The legacy delegation calls
                // below stay byte-for-byte unchanged for in-flight jobs.
                $action->fanOut(
                    $this->post,
                    $this->options,
                    $runToken,
                    $this->operationId,
                    $this->leaseId,
                    $jobId,
                    $attempt,
                );

                return;
            }

            if ($this->operationId === null && $this->leaseId === null) {
                $action->handle($this->post, $this->options, $runToken, jobId: $jobId, attempt: $attempt);

                return;
            }

            $action->handle(
                $this->post,
                $this->options,
                $runToken,
                $this->operationId,
                $this->leaseId,
                $jobId,
                $attempt,
            );
        } catch (PublishWaitException $exception) {
            // D-08/D-10/D-14: the SAME job returns to the queue with the
            // provider delay. release() re-pushes the original payload and
            // increments the worker attempt; the authoritative poll counter is
            // on the publish_groups row. No new wait job and no failed() path.
            $this->release($exception->delaySeconds);
        }
    }

    /**
     * The terminal twin of the action-level retry event: one finalize(failed)
     * row per exhausted run (WR-03). The same-run existence check makes a
     * repeated failed() idempotent and prevents an action-level deterministic
     * finalize from being doubled (T-01-13/T-01-14).
     *
     * @param  array{workspaceId: int, publishableId: int, runToken: ?string, operationId: ?string, durationMs: ?int}  $context
     */
    private function recordTerminalFailure(array $context): void
    {
        $finalizeExists = PublishEvent::query()
            ->where('publishable_type', Post::class)
            ->where('publishable_id', $context['publishableId'])
            ->where('stage', 'finalize')
            ->where('run_token', $context['runToken'])
            ->exists();

        if ($finalizeExists) {
            return;
        }

        $this->publishEventRecorder()->record(PublishEventData::finalize(
            workspaceId: $context['workspaceId'],
            publishableType: Post::class,
            publishableId: $context['publishableId'],
            outcome: 'failed',
            jobId: $this->job?->uuid(),
            operationId: $context['operationId'],
            runToken: $context['runToken'],
            durationMs: $context['durationMs'],
        ));
    }

    /**
     * The single swappable seam for the publish-event write (D-06). Resolved
     * lazily so no recorder work sits inside a DB transaction (D-07).
     */
    private function publishEventRecorder(): PublishEventRecorder
    {
        return app(PublishEventRecorder::class);
    }

    private function isCurrentRun(Post $post, ?string $runToken = null): bool
    {
        $progress = $post->publish_progress;
        $storedToken = is_array($progress) ? ($progress['run_token'] ?? null) : null;
        $runToken ??= $this->runTokenOrNull();

        if ($runToken === null) {
            return ! is_string($storedToken) || trim($storedToken) === '';
        }

        return is_string($storedToken) && hash_equals($storedToken, $runToken);
    }

    private function runTokenOrNull(): ?string
    {
        return isset($this->runToken) ? $this->runToken : null;
    }

    private function effectiveRunTokenOrNull(): ?string
    {
        return isset($this->effectiveRunToken) ? $this->effectiveRunToken : null;
    }
}
