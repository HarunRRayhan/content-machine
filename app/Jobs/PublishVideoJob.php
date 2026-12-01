<?php

namespace App\Jobs;

use App\Actions\Postsyncer\PublishVideoAction;
use App\Models\Video;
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
use Throwable;

class PublishVideoJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Video media is downloaded and re-uploaded as files (up to ~300 MB per
    // video), so match the post job and the worker's 900-second timeout.
    public const TIMEOUT_SECONDS = 900;

    public const UNIQUE_FOR_SECONDS = 3600;

    public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;

    public int $timeout = self::TIMEOUT_SECONDS;

    // D-10: the application's 12-poll cap governs; the framework must not kill
    // the job first. The backoff array stays byte-unchanged for compatibility
    // but is never used as the poll schedule — release() carries the delay.
    public int $tries = 20;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60, 300];

    /**
     * Opt-in fan-out (D-16/D-04): new enqueues set this explicitly, while jobs
     * already serialized on the queue deserialize with the default false and
     * keep their legacy synchronous path.
     */
    public bool $fanOut = false;

    /**
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool}  $options
     */
    public function __construct(
        public readonly Video $video,
        public readonly array $options = [],
        public readonly ?string $runToken = null,
        bool $fanOut = false,
    ) {
        $this->fanOut = $fanOut;
        $this->onConnection('postsyncer')->onQueue(
            (string) config('queue.connections.postsyncer.queue', 'postsyncer'),
        );
    }

    private ?string $effectiveRunToken = null;

    /**
     * Keep duplicate deliveries and visibility-timeout redeliveries from
     * running beside the original publish attempt.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'postsyncer:video:'.$this->video->getKey(),
                60,
                self::OVERLAP_EXPIRES_AFTER_SECONDS,
            ))->shared(),
        ];
    }

    public function uniqueId(): string
    {
        return 'video:'.$this->video->getKey().':run:'.($this->runTokenOrNull() ?? 'legacy');
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }

    public function failed(?Throwable $exception): void
    {
        $video = $this->video->fresh();

        if ($video === null) {
            return;
        }

        $recorded = DB::transaction(function () use ($video, $exception): bool {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->first();

            // A split video handed over to SocialReins is no longer PostSyncer's to fail.
            if ($lockedVideo === null
                || ! $this->isCurrentRun($lockedVideo)
                || $lockedVideo->publish_state === 'succeeded'
                || ($lockedVideo->publish_progress['driver'] ?? null) === SocialreinsConfig::DRIVER) {
                return false;
            }

            $progress = $lockedVideo->publish_progress;

            $unknownOutcome = false;
            if (is_array($progress)) {
                $current = $progress['current'] ?? null;
                $unknownOutcome = $current !== null || ($progress['state'] ?? null) === 'uncertain';
                $progress['state'] = $unknownOutcome ? 'uncertain' : 'failed';
            }

            $error = $exception?->getMessage()
                ?? 'The PostSyncer publish job failed.';
            if ($unknownOutcome) {
                $error = 'PostSyncer create outcome is uncertain. Reconcile PostSyncer before retrying. '
                    .$error;
            }

            $lockedVideo->forceFill([
                'publish_state' => 'failed',
                'publish_error' => $error,
                'publish_progress' => $progress,
            ])->save();

            return true;
        });

        if ($recorded && $exception !== null) {
            report($exception);
        }
    }

    public function handle(PublishVideoAction $action): void
    {
        $video = $this->video->fresh();
        $runToken = $this->runTokenOrNull();
        if ($runToken === null && $video !== null) {
            $storedToken = is_array($video->publish_progress)
                ? ($video->publish_progress['run_token'] ?? null)
                : null;
            $runToken = is_string($storedToken) && trim($storedToken) !== ''
                ? $storedToken
                : null;
        }

        if ($video !== null && ! $this->isCurrentRun($video, $runToken)) {
            return;
        }

        // Publish-event correlation (OBS-01). Null when this job instance was
        // constructed/handled outside a queue worker (direct tests, sync
        // dispatch fallbacks) — events stay queryable via operation/run ids.
        $jobId = $this->job?->uuid();
        $attempt = $this->job?->attempts();

        if ($this->fanOut) {
            // Opt-in per-group fan-out (D-16). The legacy delegation calls
            // below stay byte-for-byte unchanged for in-flight jobs.
            try {
                $action->fanOut(
                    $this->video,
                    $this->options,
                    $runToken,
                    jobId: $jobId,
                    attempt: $attempt,
                );
            } catch (PublishWaitException $exception) {
                $this->releaseWait($exception);
            }

            return;
        }

        if ($runToken === null) {
            try {
                $action->handle($this->video, $this->options, jobId: $jobId, attempt: $attempt);
            } catch (PublishWaitException $exception) {
                $this->releaseWait($exception);
            } finally {
                $progress = $this->video->fresh()?->publish_progress;
                $this->effectiveRunToken = is_array($progress)
                    && is_string($progress['run_token'] ?? null)
                    ? $progress['run_token']
                    : null;
            }

            return;
        }

        $this->effectiveRunToken = $runToken;

        try {
            $action->handle($this->video, $this->options, $runToken, jobId: $jobId, attempt: $attempt);
        } catch (PublishWaitException $exception) {
            $this->releaseWait($exception);
        }
    }

    /**
     * D-08/D-10/D-14: the SAME job returns to the queue with the provider
     * delay. release() re-pushes the original payload and advances the worker
     * attempt; the authoritative poll counter is on the publish_groups row.
     * No dedicated wait job and no failed() path.
     */
    private function releaseWait(PublishWaitException $exception): void
    {
        $this->release($exception->delaySeconds);
    }

    private function isCurrentRun(Video $video, ?string $runToken = null): bool
    {
        $progress = $video->publish_progress;
        $storedToken = is_array($progress) ? ($progress['run_token'] ?? null) : null;

        $runToken ??= $this->effectiveRunTokenOrNull() ?? $this->runTokenOrNull();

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
