<?php

namespace App\Actions\Postsyncer;

use App\Actions\Socialreins\EnqueueSocialreinsPublishAction;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\TelegramPostRequest;
use App\Models\Workspace;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Socialreins\SocialreinsConfig;
use App\Support\Telegram\TelegramPublishRequests;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class EnqueuePostPublishAction
{
    public function __construct(
        private readonly ?PostPublishPlanner $planner = null,
    ) {}

    /**
     * Queue a PostSyncer publish for a post. The worker runs PublishPostJob.
     *
     * `append_missing` (set only by trusted callers) lets a post that already has
     * PostSyncer groups schedule additional (language, platform) pairs without
     * touching the existing groups. See appendMissingPlan().
     *
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool, telegram_request_id?: int, append_missing?: bool}  $options
     */
    public function handle(Post $post, Workspace $workspace, array $options = []): Post
    {
        abort_if($post->workspace_id !== $workspace->id, 404);

        if (SocialreinsConfig::routesToSocialreins($post, $workspace, $options)) {
            return app(EnqueueSocialreinsPublishAction::class)->handle($post, $workspace, $options);
        }

        // Only a post still on PostSyncer gets here once it is off (routesToSocialreins()).
        if (! SocialreinsConfig::postsyncerEnabled($workspace)) {
            throw ValidationException::withMessages([
                'publish' => __('PostSyncer is off for this workspace and this post still has a PostSyncer publish. Move it with socialreins:move-off-postsyncer.'),
            ]);
        }

        $config = PostsyncerConfig::fromWorkspace($workspace);

        if (! $config->isReadyForPublish()) {
            throw ValidationException::withMessages([
                'publish' => __('PostSyncer is not configured for publishing.'),
            ]);
        }

        $filtered = array_filter($options, fn ($value) => $value !== null);

        $queued = DB::transaction(function () use ($post, $workspace, $filtered): Post {
            $this->assertAtomicQueueConfiguration();

            $lockedWorkspace = Workspace::query()
                ->whereKey($workspace->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPost = Post::query()
                ->whereKey($post->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($lockedPost->workspace_id !== $workspace->id, 404);

            // The route was read before these locks: never start on the other driver's post.
            if (SocialreinsConfig::routesToSocialreins($lockedPost, $lockedWorkspace, $filtered)) {
                throw ValidationException::withMessages([
                    'publish' => __('The publish route changed. Try again.'),
                ]);
            }

            if (($lockedPost->approval_state ?? 'approved') !== 'approved') {
                throw ValidationException::withMessages([
                    'publish' => __('This post needs human approval before it can be published.'),
                ]);
            }

            if (in_array($lockedPost->publish_state, ['queued', 'running'], true)) {
                throw ValidationException::withMessages([
                    'publish' => __('A publish is already in progress.'),
                ]);
            }

            if ($lockedPost->status === 'blocked') {
                throw ValidationException::withMessages([
                    'publish' => __('This post is blocked. Unblock it before publishing.'),
                ]);
            }

            $baseGroups = null;

            if ($this->alreadyPublishedOnPostsyncer($lockedPost)) {
                if ($this->isResumableAppend($lockedPost)) {
                    // A failed append resumes with its stored options; the
                    // existing groups are untouched until it finalizes.
                } elseif (($filtered['append_missing'] ?? false) === true) {
                    $baseGroups = $this->appendMissingPlan($lockedPost, $workspace, $filtered);
                } else {
                    throw ValidationException::withMessages([
                        'publish' => __('This post already has PostSyncer posts. Republish is not supported yet.'),
                    ]);
                }
            } else {
                // Nothing to append to: behave exactly like a first publish.
                unset($filtered['append_missing']);
            }

            // A new post SocialReins covers only in part: PostSyncer takes its platforms
            // now, and ContinueSplitOnSocialreinsAction sends the rest once this succeeds.
            $split = $baseGroups === null ? SocialreinsConfig::splitOf($lockedPost, $lockedWorkspace, $filtered) : null;
            if ($split !== null) {
                $split = [
                    'socialreins' => [
                        // The request id travels with the SocialReins half, which closes the request.
                        ...array_intersect_key($filtered, array_flip(['when', 'confirm_ask', 'telegram_request_id'])),
                        'platforms' => $split['socialreins'],
                    ],
                    'postsyncer' => $split['postsyncer'],
                ];
                $filtered['platforms'] = $split['postsyncer'];
            }

            $isRetry = $lockedPost->publish_state === 'failed' && $baseGroups === null;
            $progress = $baseGroups !== null ? null : $lockedPost->publish_progress;
            $runToken = (string) Str::uuid();

            if ($progress !== null) {
                $requestedRequestId = $this->telegramRequestId($filtered);
                $storedRequestId = $this->telegramRequestId(
                    is_array($progress['options'] ?? null) ? $progress['options'] : [],
                );

                if ($requestedRequestId !== null && $requestedRequestId !== $storedRequestId) {
                    throw ValidationException::withMessages([
                        'publish' => __('This retry belongs to a different Telegram publish request.'),
                    ]);
                }

                [$filtered, $progress] = $this->resumeOptions($lockedPost, $filtered);
            } else {
                $progress = $this->newProgress($filtered, $runToken);

                if ($baseGroups !== null) {
                    $progress['base_groups'] = $baseGroups;
                }

                if ($split !== null) {
                    $progress['split'] = $split;
                }
            }

            $telegramRequest = TelegramPublishRequests::admit($lockedPost, $this->telegramRequestId($filtered), $isRetry);

            // A retry is a new run even when it resumes the same operation.
            // This fences off an automatic queue retry still holding the old
            // job's serialized options.
            $progress['run_token'] = $runToken;
            $progress['state'] = 'queued';

            $lockedPost->forceFill([
                'publish_state' => 'queued',
                'publish_error' => null,
                'publish_progress' => $progress,
                'publish_claimed_at' => null,
                'publish_lease_id' => (string) Str::uuid(),
            ])->save();

            if ($telegramRequest?->state === TelegramPostRequest::FAILED) {
                $telegramRequest->forceFill([
                    'state' => TelegramPostRequest::APPROVED,
                    'error_message' => null,
                ])->save();
            }

            // The database queue uses the same connection as this transaction.
            // Insert the job atomically with the queued checkpoint so a queue
            // write failure rolls the record back instead of leaving it stuck.
            $this->dispatchJob(
                $lockedPost,
                $filtered,
                $runToken,
                is_string($progress['operation_id'] ?? null) ? $progress['operation_id'] : null,
                (string) $lockedPost->publish_lease_id,
            );

            return $lockedPost;
        });

        return $queued->fresh() ?? $queued;
    }

    /**
     * @return bool true when the post failed mid-way through an append operation
     */
    private function isResumableAppend(Post $post): bool
    {
        $progress = $post->publish_progress;

        return $post->publish_state === 'failed'
            && is_array($progress)
            && is_array($progress['options'] ?? null)
            && ($progress['options']['append_missing'] ?? false) === true
            && is_array($progress['base_groups'] ?? null);
    }

    /**
     * Validate an append-only publish for a post that already has PostSyncer
     * groups and return the snapshot of those groups to preserve.
     *
     * Rules: explicit platforms and a schedule are required; the post must be
     * settled (succeeded/idle) so no failed or uncertain operation is
     * overwritten; at least one requested (language, platform) pair must be
     * new, and every requested platform must produce a group, otherwise the
     * whole request is refused naming the platforms that are already
     * scheduled or not publishable.
     *
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    private function appendMissingPlan(Post $post, Workspace $workspace, array $options): array
    {
        $fail = static fn (string $key, string $message) => ValidationException::withMessages([$key => $message]);

        $when = $options['when'] ?? null;
        if (! is_string($when) || trim($when) === '') {
            throw $fail('when', __('Adding platforms to an already-scheduled post requires an explicit schedule time (when).'));
        }

        $platforms = $options['platforms'] ?? null;
        if (! is_array($platforms) || $platforms === []) {
            throw $fail('platforms', __('Specify the platforms to add to this already-scheduled post.'));
        }

        if (! in_array($post->publish_state, ['succeeded', 'idle', null], true)) {
            throw $fail('publish', __('Resolve the post\'s current publish state before adding platforms.'));
        }

        $requested = array_values(array_unique(array_map(
            fn (mixed $platform): string => strtolower(trim((string) $platform)),
            $platforms,
        )));

        $planner = $this->planner ?? app(PostPublishPlanner::class);
        $config = PostsyncerConfig::fromWorkspace($workspace);

        try {
            $existing = $planner->existingPairs($post);
            $candidates = $planner->candidatePairs($post, ['platforms' => $requested]);
            $groups = $planner->plan($post, $config, $options);
        } catch (PostsyncerException|InvalidArgumentException $exception) {
            throw $fail('publish', $exception->getMessage());
        }

        $planned = [];
        foreach ($groups as $group) {
            foreach ($group->platforms as $platform) {
                $planned[$platform] = true;
            }
        }

        $already = [];
        $unavailable = [];
        foreach ($requested as $platform) {
            if (isset($planned[$platform])) {
                continue;
            }

            $pairs = array_filter($candidates, fn (array $pair): bool => $pair[1] === $platform);
            $covered = $pairs !== [] && array_filter(
                $pairs,
                fn (array $pair): bool => ! isset($existing[$pair[0]."\0".$pair[1]]),
            ) === [];

            if ($covered) {
                $already[] = $platform;
            } else {
                $unavailable[] = $platform;
            }
        }

        if ($already !== [] || $unavailable !== []) {
            $parts = [];
            if ($already !== []) {
                $parts[] = __('already scheduled on PostSyncer: :platforms', ['platforms' => implode(', ', $already)]);
            }
            if ($unavailable !== []) {
                $parts[] = __('not publishable (no caption, disabled, or gated off): :platforms', ['platforms' => implode(', ', $unavailable)]);
            }

            throw $fail('platforms', __('Nothing was scheduled. Requested platforms are :reasons.', ['reasons' => implode('; ', $parts)]));
        }

        if ($groups === []) {
            throw $fail('platforms', __('No new PostSyncer groups could be planned for the requested platforms.'));
        }

        /** @var list<array<string, mixed>> $base */
        $base = array_values($post->postsyncer['groups']);

        return $base;
    }

    private function assertAtomicQueueConfiguration(): void
    {
        if (config('queue.connections.postsyncer.driver') !== 'database') {
            throw ValidationException::withMessages([
                'publish' => __('The PostSyncer queue must use the database driver for atomic publish enqueueing.'),
            ]);
        }

        $queueConnection = config('queue.connections.postsyncer.connection')
            ?: config('database.default');

        if ((string) $queueConnection !== (string) DB::getDefaultConnection()) {
            throw ValidationException::withMessages([
                'publish' => __('The PostSyncer queue must use the application database connection for atomic publish enqueueing.'),
            ]);
        }
    }

    /**
     * Release Laravel's unique lock if the database queue insert fails. The
     * lock is acquired by PendingDispatch before the job is inserted.
     *
     * @param  array<string, mixed>  $options
     */
    private function dispatchJob(
        Post $post,
        array $options,
        string $runToken,
        ?string $operationId,
        string $leaseId,
    ): void {
        $job = new PublishPostJob($post, $options, $runToken, $operationId, $leaseId);

        try {
            $pending = dispatch($job)->beforeCommit();
            unset($pending);
        } catch (Throwable $exception) {
            (new UniqueLock(app(CacheRepository::class)))->release($job);

            throw $exception;
        }
    }

    /**
     * A retry must use the original operation options. In particular, an
     * omitted `when` must not turn an interrupted schedule into publish-now.
     *
     * @param  array<string, mixed>  $requested
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function resumeOptions(Post $post, array $requested): array
    {
        if ($post->publish_state !== 'failed' || ! is_array($post->publish_progress)) {
            throw ValidationException::withMessages([
                'publish' => __('This post has an invalid PostSyncer retry state.'),
            ]);
        }

        $progress = $post->publish_progress;
        $current = $progress['current'] ?? null;
        $state = $progress['state'] ?? null;

        $currentPhase = is_array($current) ? ($current['phase'] ?? null) : null;
        if ($state === 'uncertain' || ($current !== null && $currentPhase !== 'retryable')) {
            throw ValidationException::withMessages([
                'publish' => __('A PostSyncer create has an unknown outcome. Reconcile it before retrying.'),
            ]);
        }

        if ($state !== 'failed') {
            throw ValidationException::withMessages([
                'publish' => __('This post cannot be resumed from its current PostSyncer state.'),
            ]);
        }

        $options = $progress['options'] ?? null;

        if (! is_array($options)) {
            throw ValidationException::withMessages([
                'publish' => __('The original PostSyncer publish options are missing.'),
            ]);
        }

        // Schedule and platform changes could target a different operation.
        // The confirmation gate is safe to change only before any external
        // progress has been checkpointed, which lets a failed ask-gated
        // preflight be approved from the retry dialog.
        if (array_key_exists('confirm_ask', $requested)
            && (bool) ($requested['confirm_ask'] ?? false)
                !== (bool) ($options['confirm_ask'] ?? false)) {
            if ($this->hasCompletedGroups($progress)
                || ($progress['current'] ?? null) !== null) {
                throw ValidationException::withMessages([
                    'publish' => __('Only the ask-platform confirmation may change when retrying a publish.'),
                ]);
            }

            $options['confirm_ask'] = (bool) $requested['confirm_ask'];
            $progress['options'] = $options;
            $progress['plan_hash'] = null;
            $progress['planned_groups'] = [];
        }

        // A schedule that passed before anything was sent can never be met, so
        // a retry may move it to a new future time.
        $when = $requested['when'] ?? null;
        if (is_string($when) && $this->canMoveMissedSchedule($post, $progress, $when)) {
            $progress['rescheduled'][] = [
                'from' => $options['when'],
                'to' => $when,
                'dropped_current' => $progress['current'] ?? null,
                'at' => now()->toISOString(),
            ];
            $options['when'] = $when;
            $progress['options'] = $options;
            if (isset($progress['split']['socialreins']['when'])) {
                $progress['split']['socialreins']['when'] = $when;
            }
            $progress['current'] = null;
            $progress['plan_hash'] = null;
            $progress['planned_groups'] = [];
        }

        // All other values are intentionally ignored on resume. This
        // preserves the original schedule even when a retry caller sends no
        // options at all.
        return [$options, $progress];
    }

    /**
     * True only while no group was completed or skipped (a retryable checkpoint
     * means PostSyncer holds no post for it), the stored time is past and the
     * new one is in the future.
     *
     * @param  array<string, mixed>  $progress
     */
    private function canMoveMissedSchedule(Post $post, array $progress, string $when): bool
    {
        $stored = $progress['options']['when'] ?? null;

        if (! is_string($stored) || trim($stored) === '' || trim($when) === ''
            || $this->hasCompletedGroups($progress)
            || ($progress['abandoned'] ?? []) !== []
            || ($progress['options']['append_missing'] ?? false) === true) {
            return false;
        }

        // Times without an offset are workspace time, as in PostPublishPlanner.
        $timezone = $post->workspace?->timezone;
        $timezone = is_string($timezone) && trim($timezone) !== '' ? $timezone : 'Asia/Dhaka';

        try {
            return CarbonImmutable::parse($stored, $timezone)->isPast()
                && CarbonImmutable::parse($when, $timezone)->isFuture();
        } catch (InvalidFormatException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function hasCompletedGroups(array $progress): bool
    {
        return (is_array($progress['completed_groups'] ?? null)
            && $progress['completed_groups'] !== [])
            || ($progress['skipped_groups'] ?? []) !== [];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function newProgress(array $options, string $runToken): array
    {
        return [
            'version' => 1,
            'operation_id' => (string) Str::uuid(),
            'run_token' => $runToken,
            'options' => $options,
            'plan_hash' => null,
            'planned_groups' => [],
            'completed_groups' => [],
            'current' => null,
            'state' => 'queued',
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function telegramRequestId(array $options): ?int
    {
        try {
            return TelegramPublishRequests::idFrom($options);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'publish' => __('The Telegram publish request is invalid.'),
            ]);
        }
    }

    private function alreadyPublishedOnPostsyncer(Post $post): bool
    {
        $groups = $post->postsyncer['groups'] ?? null;

        if (! is_array($groups)) {
            return false;
        }

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            if ($this->hasPostId($group['post_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function hasPostId(mixed $postId): bool
    {
        if (is_int($postId) || is_float($postId)) {
            return $postId > 0;
        }

        return is_string($postId) && trim($postId) !== '';
    }
}
