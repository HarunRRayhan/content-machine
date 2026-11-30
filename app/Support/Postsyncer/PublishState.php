<?php

namespace App\Support\Postsyncer;

use App\Data\Observability\PublishEventData;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\TelegramPostRequest;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Telegram\TelegramPublishRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The one shared publish-state boundary for the post and video orchestrators
 * (D-01/D-05/D-08). Concrete, path-aware and deliberately NOT a contract or a
 * container binding (D-08). It owns the duplicate-delivery guard, the
 * lease/run-token checks, the `publish_progress` read-modify-write inside a
 * single locked transaction (D-02/D-03), the fail-closed plan-hash comparison
 * (staged here until Plan 05 relocates it to PlanReconciler), and direct
 * recorder emission ONLY after a transaction has returned (D-07).
 *
 * The post and video models are asymmetric: Post has `publish_claimed_at` /
 * `publish_lease_id`, Video does not. Every lease step is therefore guarded by
 * a subject-type check — video never sees a lease column (D-06, Pitfall 1).
 *
 * Pure, dependency-free helpers are static so both orchestrators can delegate
 * to the same implementation from any entry point (including operator
 * reconciliation methods that run outside handle()). Config, workspace and
 * recorder remain constructor-injected for the state-changing operations
 * (D-04).
 */
final class PublishState
{
    public function __construct(
        private readonly PostsyncerConfig $config,
        private readonly Workspace $workspace,
        private readonly PublishEventRecorder $recorder,
    ) {}

    /**
     * The config derived from the workspace at construction. The orchestrators
     * build a fresh PublishState after claiming so this always reflects the
     * publishable's current workspace (never CurrentWorkspace on a worker).
     */
    public function config(): PostsyncerConfig
    {
        return $this->config;
    }

    /**
     * The workspace this state was built for — the tenant boundary injected at
     * construction (D-04).
     */
    public function workspace(): Workspace
    {
        return $this->workspace;
    }

    /**
     * D-03: the duplicate-delivery guard, called by both orchestrators at the
     * top of handle(). A finalized content item that already owns a public
     * PostSyncer group must never create a second one.
     */
    public static function alreadySucceeded(Post|Video $subject): bool
    {
        return $subject->publish_state === 'succeeded'
            && self::hasExistingPublicGroup($subject);
    }

    public static function hasExistingPublicGroup(Post|Video $subject): bool
    {
        $groups = $subject->postsyncer['groups'] ?? null;

        if (! is_array($groups)) {
            return false;
        }

        foreach ($groups as $group) {
            if (is_array($group) && self::hasExistingPostId($group['post_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $progress
     */
    public static function hasRunToken(?array $progress): bool
    {
        return is_string($progress['run_token'] ?? null)
            && trim($progress['run_token']) !== '';
    }

    /**
     * Run-token comparison stays hash_equals on the exact string (ARCH-02
     * precision edge). No token/case normalization is performed.
     *
     * @param  array<string, mixed>|null  $progress
     */
    public static function runTokenMatches(?array $progress, string $runToken): bool
    {
        return self::hasRunToken($progress)
            && hash_equals((string) $progress['run_token'], $runToken);
    }

    /**
     * D-02: one read-modify-write, under a row lock, for both paths. The post
     * branch keeps its lease + approval conditions and refreshes the claim
     * timestamp; the video branch writes only `publish_progress` and never
     * touches a lease column (D-06/Pitfall 1). No recorder call happens here —
     * emission is the caller's responsibility after this returns (D-07).
     *
     * @param  array<string, mixed>  $progress
     */
    public function saveProgressForRun(
        Post|Video $subject,
        array $progress,
        string $runToken,
        ?string $leaseId = null,
    ): bool {
        return DB::transaction(function () use ($subject, $progress, $runToken, $leaseId): bool {
            if ($subject instanceof Post) {
                $locked = Post::query()
                    ->whereKey($subject->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($locked === null
                    || (! self::runTokenMatches($locked->publish_progress, $runToken)
                        && ! ($locked->publish_progress === null
                            && $locked->publish_state === 'running'))
                    || ($locked->approval_state ?? 'approved') !== 'approved'
                    || ($leaseId !== null && $locked->publish_lease_id !== $leaseId)
                    || ($leaseId !== null
                        && ($locked->publish_claimed_at === null
                            || $locked->publish_claimed_at->isBefore(now()->subSeconds(PublishPostJob::LEASE_SECONDS))))) {
                    return false;
                }

                $request = self::lockTelegramRequest($locked, $progress['options'] ?? []);
                if ($request !== null && $request->state !== TelegramPostRequest::APPROVED) {
                    return false;
                }

                $locked->forceFill([
                    'publish_progress' => $progress,
                    'publish_claimed_at' => $leaseId === null ? $locked->publish_claimed_at : now(),
                ])->save();

                return true;
            }

            $locked = Video::query()
                ->whereKey($subject->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null
                || (! self::runTokenMatches($locked->publish_progress, $runToken)
                    && ! ($locked->publish_progress === null
                        && $locked->publish_state === 'running'))) {
                return false;
            }

            $locked->update(['publish_progress' => $progress]);

            return true;
        });
    }

    /**
     * D-07: checkpoint emission through the injected recorder, called by the
     * orchestrators ONLY after saveProgressForRun()'s transaction returned.
     * The payload carries ids/counts/stages only.
     *
     * @param  array<string, mixed>  $progress
     */
    public function recordCheckpointEvent(
        Post|Video $subject,
        string $groupKey,
        int $completedCount,
        array $progress,
        ?string $jobId,
        ?string $operationId,
        string $runToken,
    ): void {
        $this->recorder->record(PublishEventData::checkpoint(
            workspaceId: $subject->workspace_id,
            publishableType: $subject::class,
            publishableId: (int) $subject->getKey(),
            groupKey: $groupKey,
            jobId: $jobId,
            operationId: $operationId,
            runToken: $runToken,
            provider: 'postsyncer',
            payload: [
                'group' => $groupKey,
                'completed' => $completedCount,
                'phase' => is_array($progress['current'] ?? null)
                    ? ($progress['current']['phase'] ?? null)
                    : 'completed',
            ],
        ));
    }

    /**
     * The fail-closed plan snapshot check. This is the SINGLE staged home at
     * this PR — Plan 05 relocates it to PlanReconciler. The current plan is
     * computed by the orchestrator (planMetadata stays with the planners until
     * Plan 05) and passed through $currentPlanFactory so hashing stays
     * byte-identical and has exactly one owner here.
     *
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>}  $plan
     * @param  callable(): array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $currentPlanFactory
     */
    public function assertPlanUnchanged(
        Post|Video $subject,
        array $plan,
        string $runToken,
        ?string $leaseId,
        callable $currentPlanFactory,
    ): bool {
        $subject->refresh();
        if (! self::runTokenMatches($subject->publish_progress, $runToken)
            || ($subject instanceof Post
                && $leaseId !== null
                && ($subject->publish_lease_id !== $leaseId
                    || ($subject->publish_claimed_at === null
                        || $subject->publish_claimed_at->isBefore(now()->subSeconds(PublishPostJob::LEASE_SECONDS)))))) {
            return false;
        }

        // $subject is refreshed in place above, so the captured orchestrator
        // closure recomputes the plan from the same fresh model state.
        $currentPlan = $currentPlanFactory();

        if ($currentPlan['hash'] !== $plan['hash']
            || $currentPlan['groups'] !== $plan['groups']) {
            throw new PostsyncerException(
                ($subject instanceof Post ? 'The post' : 'The video')
                .' changed while the PostSyncer publish was running. '
                .'Retry requires a new publish plan.'
            );
        }

        $subject->refresh();

        if (! self::runTokenMatches($subject->publish_progress, $runToken)) {
            return false;
        }

        if ($subject instanceof Post && $leaseId !== null) {
            return $subject->publish_lease_id === $leaseId
                && $subject->publish_claimed_at !== null
                && $subject->publish_claimed_at->isAfter(now()->subSeconds(PublishPostJob::LEASE_SECONDS));
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    public static function assertProgressShape(
        string $subjectNoun,
        array $progress,
        ?callable $supplementalGroups = null,
    ): void {
        $invalid = 'PostSyncer publish progress is invalid. Reconcile the '.$subjectNoun.' before retrying.';
        $state = $progress['state'] ?? null;
        $plannedGroups = $progress['planned_groups'] ?? null;
        $completedGroups = $progress['completed_groups'] ?? null;

        if (($progress['version'] ?? null) !== 1
            || ! is_string($progress['operation_id'] ?? null)
            || trim($progress['operation_id']) === ''
            || ! in_array($state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)
            || ! is_array($progress['options'] ?? null)
            || ! is_array($plannedGroups)
            || ! is_array($completedGroups)) {
            throw new PostsyncerException($invalid);
        }

        if (array_key_exists('run_token', $progress)
            && (! is_string($progress['run_token']) || trim($progress['run_token']) === '')) {
            throw new PostsyncerException($invalid);
        }

        foreach ($plannedGroups as $planned) {
            if (! is_array($planned)
                || ! is_int($planned['index'] ?? null)
                || ! is_string($planned['group_key'] ?? null)
                || trim($planned['group_key']) === '') {
                throw new PostsyncerException($invalid);
            }
        }

        foreach ($completedGroups as $completed) {
            if (! is_array($completed)
                || ! is_int($completed['index'] ?? null)
                || ! is_string($completed['group_key'] ?? null)
                || ! self::hasExistingPostId($completed['post_id'] ?? null)
                || (array_key_exists('expected_payload', $completed)
                    && ! is_array($completed['expected_payload']))) {
                throw new PostsyncerException($invalid);
            }
        }

        $current = $progress['current'] ?? null;
        if ($current !== null
            && (! is_array($current)
                || ! is_int($current['index'] ?? null)
                || ! is_string($current['group_key'] ?? null)
                || ! is_string($current['idempotency_key'] ?? null)
                || trim($current['idempotency_key']) === ''
                || ! in_array(($current['phase'] ?? null), ['uploading', 'creating', 'retryable'], true)
                || ! is_array($current['media_ids'] ?? null)
                || (array_key_exists('media_urls', $current)
                    && ! is_array($current['media_urls']))
                || (array_key_exists('expected_payload', $current)
                    && ! is_array($current['expected_payload'])))) {
            throw new PostsyncerException($invalid);
        }

        if (is_array($current) && ($current['phase'] ?? null) === 'uploading'
            && (! is_array($current['media_urls'] ?? null) || $current['media_urls'] === [])) {
            throw new PostsyncerException($invalid);
        }

        if ($subjectNoun === 'post' && $supplementalGroups !== null) {
            if (array_key_exists('supplemental_groups', $progress)
                && ! is_array($progress['supplemental_groups'])) {
                throw new PostsyncerException(
                    'PostSyncer publish progress has invalid supplemental groups.'
                );
            }

            foreach ($supplementalGroups($progress) as $supplemental) {
                if (! self::hasExistingPostId($supplemental['post_id'] ?? null)
                    || ! is_string($supplemental['status'] ?? null)
                    || ! is_string($supplemental['language'] ?? null)
                    || ! is_array($supplemental['platforms'] ?? null)
                    || $supplemental['platforms'] === []) {
                    throw new PostsyncerException(
                        'PostSyncer publish progress has invalid supplemental groups.'
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     * @param  list<PublishGroup>  $groups
     * @param  callable(array<string, mixed>, array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}, PostsyncerConfig, list<PublishGroup>): array<string, mixed>  $repairLegacy
     * @param  callable(array<string, mixed>|null, array<string, mixed>): bool  $optionsMatch
     * @return array<string, mixed>|null
     */
    public function prepareProgress(
        Post|Video $subject,
        ?array $existing,
        array $plan,
        string $runToken,
        ?string $publishError,
        array $groups,
        ?string $leaseId = null,
        ?callable $repairLegacy = null,
        ?callable $optionsMatch = null,
    ): ?array {
        if ($existing === null) {
            $progress = [
                'version' => 1,
                'operation_id' => (string) Str::uuid(),
                'run_token' => $runToken,
                'options' => $plan['options'],
                'plan_hash' => $plan['hash'],
                'planned_groups' => $plan['groups'],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ];

            if (! $this->saveProgressForRun($subject, $progress, $runToken, $leaseId)) {
                return null;
            }

            return $progress;
        }

        self::assertProgressShape(
            $subject instanceof Post ? 'post' : 'video',
            $existing,
            $subject instanceof Post ? self::supplementalGroupsFromContext(...) : null,
        );

        $legacyAccountFailure = LegacyPublishProgress::isMissingAccountFailure(
            $publishError,
            $existing,
        );

        if ($legacyAccountFailure && $repairLegacy !== null) {
            $existing = $repairLegacy($existing, $plan, $this->config, $groups);
        }

        if (! $legacyAccountFailure
            && (self::hasUnknownCurrent($existing)
                || ($existing['state'] ?? null) === 'uncertain')) {
            throw new PostsyncerException(
                'A PostSyncer media upload or create has an unknown outcome. Resolve it before retrying.'
            );
        }

        if ($optionsMatch === null || ! $optionsMatch($existing['options'] ?? null, $plan['options'])) {
            throw new PostsyncerException(
                'The publish options changed since this operation started. '
                .'Reconcile the existing PostSyncer posts before retrying.'
            );
        }

        $existing = self::reconcileStoredPlan($existing, $plan);

        self::assertCompletedGroupsBelongToPlan(
            $existing,
            $plan['groups'],
            $subject instanceof Post ? 'post' : 'video',
        );

        $existing['run_token'] = $runToken;
        $existing['options'] = $plan['options'];
        $existing['state'] = 'running';
        if (! $this->saveProgressForRun($subject, $existing, $runToken, $leaseId)) {
            return null;
        }

        return $existing;
    }

    /**
     * Staged single home for every `$existing['plan_hash']` comparison reached
     * from prepareProgress (Plan 05 relocates this with PlanReconciler).
     *
     * @param  array<string, mixed>  $existing
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>}  $plan
     * @return array<string, mixed>
     */
    private static function reconcileStoredPlan(array $existing, array $plan): array
    {
        $storedHash = $existing['plan_hash'] ?? null;
        $storedGroups = $existing['planned_groups'] ?? null;

        if ($storedHash === null) {
            if ($storedGroups !== []
                || self::completedGroups($existing) !== []
                || ($existing['current'] ?? null) !== null) {
                throw new PostsyncerException(
                    'PostSyncer publish progress has no plan metadata. Reconcile it before retrying.'
                );
            }

            $existing['plan_hash'] = $plan['hash'];
            $existing['planned_groups'] = $plan['groups'];
        } elseif (! is_string($storedHash)
            || $storedHash !== $plan['hash']
            || $storedGroups !== $plan['groups']) {
            if (self::completedGroups($existing) === []
                && ($existing['current'] ?? null) === null) {
                $existing['plan_hash'] = $plan['hash'];
                $existing['planned_groups'] = $plan['groups'];
            } else {
                throw new PostsyncerException(
                    'The publish plan changed since this operation started. '
                    .'Reconcile the existing PostSyncer posts before retrying.'
                );
            }
        }

        return $existing;
    }

    /**
     * @param  array<string, mixed>|null  $localProgress
     * @param  array<string, mixed>  $options
     * @param  callable(Post, string, array<string, mixed>): void  $onFailed
     * @return bool|null True/false is whether the failure has an uncertain
     *                   outcome; null means the worker no longer owns the run.
     */
    public function recordFailureForRun(
        Post|Video $subject,
        string $runToken,
        string $originalStatus,
        ?array $localProgress,
        Throwable $exception,
        ?string $leaseId = null,
        ?string $operationId = null,
        array $options = [],
        ?callable $onFailed = null,
    ): ?bool {
        return DB::transaction(function () use (
            $subject,
            $runToken,
            $originalStatus,
            $localProgress,
            $exception,
            $leaseId,
            $operationId,
            $options,
            $onFailed,
        ): ?bool {
            $locked = $subject instanceof Post
                ? Post::query()->whereKey($subject->getKey())->lockForUpdate()->first()
                : Video::query()->whereKey($subject->getKey())->lockForUpdate()->first();

            if ($locked === null
                || (! self::runTokenMatches($locked->publish_progress, $runToken)
                    && ! ($locked->publish_progress === null
                        && $locked->publish_state === 'running'))) {
                return null;
            }

            if ($locked instanceof Post) {
                $latestProgress = $locked->publish_progress;
                if ($operationId !== null
                    && (! is_array($latestProgress) || ($latestProgress['operation_id'] ?? null) !== $operationId)
                ) {
                    return null;
                }

                if ($leaseId !== null && $locked->publish_lease_id !== $leaseId) {
                    return null;
                }

                if ($leaseId !== null
                    && ($locked->publish_claimed_at === null
                        || $locked->publish_claimed_at->isBefore(now()->subSeconds(PublishPostJob::LEASE_SECONDS)))) {
                    return null;
                }
            }

            if ($locked->publish_state === 'succeeded'
                && self::hasExistingPublicGroup($locked)) {
                return null;
            }

            $latestProgress = $locked->publish_progress;
            $failedProgress = self::failureProgress(
                $localProgress,
                is_array($latestProgress) ? $latestProgress : null,
            );

            // A definitive create rejection is safe to retry, but the media
            // registration is not. Keep its ids so the next attempt creates
            // with the already-registered media instead of uploading again.
            if (self::hasDefinitiveResponse($exception) && is_array($failedProgress)) {
                $current = $failedProgress['current'] ?? null;

                if (is_array($current)
                    && in_array(($current['phase'] ?? null), ['creating', 'retryable'], true)
                    && ($current['media_ids'] ?? []) !== []) {
                    $current['phase'] = 'retryable';
                    $failedProgress['current'] = $current;
                } elseif (! is_array($current)
                    || ($current['phase'] ?? null) !== 'uploading'
                    || ($exception instanceof PostsyncerException && $exception->safeToRetry)) {
                    $failedProgress['current'] = null;
                }
            }

            $unknownOutcome = false;
            if (is_array($failedProgress)) {
                $unknownOutcome = self::hasUnknownCurrent($failedProgress)
                    || ($failedProgress['state'] ?? null) === 'uncertain';
                $failedProgress['state'] = $unknownOutcome ? 'uncertain' : 'failed';
            }

            $error = $exception->getMessage();
            if ($unknownOutcome) {
                $phase = is_array($failedProgress['current'] ?? null)
                    ? ($failedProgress['current']['phase'] ?? null)
                    : null;
                $message = $phase === 'uploading'
                    ? 'PostSyncer media upload outcome is uncertain. Inspect and clean up PostSyncer media before retrying. '
                    : 'PostSyncer create outcome is uncertain. Reconcile PostSyncer before retrying. ';
                $error = $message.$error;
            }

            if ($locked instanceof Post) {
                $locked->forceFill([
                    'status' => $originalStatus,
                    'publish_state' => 'failed',
                    'publish_error' => $error,
                    'publish_progress' => $failedProgress,
                    'publish_claimed_at' => null,
                    'publish_lease_id' => null,
                ])->save();

                if ($onFailed !== null) {
                    $onFailed($locked, $error, $options);
                }
            } else {
                $locked->forceFill([
                    'status' => $originalStatus,
                    'publish_state' => 'failed',
                    'publish_error' => $error,
                    'publish_progress' => $failedProgress,
                ])->save();
            }

            return $unknownOutcome;
        });
    }

    /**
     * Generic stored-plan comparison used by the orchestrators' reconciliation
     * entry points so every `$progress['plan_hash']` check has one home here.
     *
     * @param  array<string, mixed>|null  $progress
     * @param  array<string, mixed>  $plan
     */
    public static function planHashMatches(?array $progress, array $plan): bool
    {
        return ($progress['plan_hash'] ?? null) === ($plan['hash'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    public static function planHashesMatch(array $left, array $right): bool
    {
        return ($left['hash'] ?? null) === ($right['hash'] ?? null);
    }

    /**
     * @param  array<string, mixed>|null  $progress
     * @param  array<string, mixed>  $plan
     */
    public static function planGroupsMatch(?array $progress, array $plan): bool
    {
        return ($progress['planned_groups'] ?? null) === ($plan['groups'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array<string, mixed>>
     */
    public static function completedGroups(array $progress): array
    {
        $groups = $progress['completed_groups'] ?? [];

        return is_array($groups)
            ? array_values(array_filter($groups, static fn (mixed $group): bool => is_array($group)))
            : [];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>|null
     */
    private static function completedGroup(array $groups, int $index, string $groupKey): ?array
    {
        foreach ($groups as $group) {
            if (($group['index'] ?? null) === $index
                && ($group['group_key'] ?? null) === $groupKey) {
                return $group;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $local
     * @param  array<string, mixed>|null  $latest
     * @return array<string, mixed>|null
     */
    public static function failureProgress(?array $local, ?array $latest): ?array
    {
        if ($local === null) {
            return $latest;
        }

        if ($latest === null
            || ($local['operation_id'] ?? null) !== ($latest['operation_id'] ?? null)) {
            return $local;
        }

        $merged = $latest;
        $completed = self::completedGroups($latest);
        foreach (self::completedGroups($local) as $localGroup) {
            $index = $localGroup['index'] ?? null;
            $groupKey = $localGroup['group_key'] ?? null;

            if (is_int($index)
                && is_string($groupKey)
                && self::completedGroup($completed, $index, $groupKey) === null) {
                $completed[] = $localGroup;
            }
        }

        usort(
            $completed,
            fn (array $left, array $right): int => ((int) ($left['index'] ?? 0))
                <=> ((int) ($right['index'] ?? 0)),
        );
        $merged['completed_groups'] = $completed;

        $localCurrent = $local['current'] ?? null;
        $latestCurrent = $latest['current'] ?? null;
        $localCurrentAlreadyCompleted = is_array($localCurrent)
            && is_int($localCurrent['index'] ?? null)
            && is_string($localCurrent['group_key'] ?? null)
            && self::completedGroup(
                $completed,
                $localCurrent['index'],
                $localCurrent['group_key'],
            ) !== null;

        if (is_array($localCurrent)
            && $latestCurrent === null
            && ! $localCurrentAlreadyCompleted) {
            $merged['current'] = $localCurrent;
        }

        return $merged;
    }

    public static function hasDefinitiveResponse(Throwable $exception): bool
    {
        return $exception instanceof PostsyncerException
            && $exception->responseReceived
            && ! $exception->outcomeUnknown;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    public static function hasUnknownCurrent(array $progress): bool
    {
        if (! array_key_exists('current', $progress) || $progress['current'] === null) {
            return false;
        }

        return ! is_array($progress['current'])
            || ($progress['current']['phase'] ?? null) !== 'retryable';
    }

    /**
     * @param  array<string, mixed>  $progress
     * @param  list<array<string, mixed>>  $plannedGroups
     */
    public static function assertCompletedGroupsBelongToPlan(
        array $progress,
        array $plannedGroups,
        string $subjectNoun = 'post',
    ): void {
        $seen = [];

        foreach (self::completedGroups($progress) as $completed) {
            $index = $completed['index'] ?? null;
            $key = $completed['group_key'] ?? null;
            $planned = is_int($index) ? ($plannedGroups[$index] ?? null) : null;

            if (! is_int($index)
                || ! is_string($key)
                || isset($seen[$index])
                || ! is_array($planned)
                || $planned['group_key'] !== $key) {
                throw new PostsyncerException(
                    'Existing PostSyncer progress does not match this '
                    .($subjectNoun === 'video' ? 'video ' : '').'publish plan. '
                    .'Reconcile it before retrying.'
                );
            }

            $seen[$index] = true;
        }
    }

    public static function hasExistingPostId(mixed $postId): bool
    {
        if (is_int($postId) || is_float($postId)) {
            return $postId > 0;
        }

        return is_string($postId) && trim($postId) !== '';
    }

    public static function hasNumericPostId(mixed $postId): bool
    {
        return is_int($postId)
            ? $postId > 0
            : is_string($postId) && ctype_digit($postId) && (int) $postId > 0;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function lockTelegramRequest(Post $post, array $options): ?TelegramPostRequest
    {
        return TelegramPublishRequests::lock($post, self::telegramRequestId($options));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function telegramRequestId(array $options): ?int
    {
        try {
            return TelegramPublishRequests::idFrom($options);
        } catch (InvalidArgumentException $exception) {
            throw new PostsyncerException($exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array<string, mixed>>
     */
    private static function supplementalGroupsFromContext(array $progress): array
    {
        $groups = $progress['supplemental_groups'] ?? [];

        return is_array($groups)
            ? array_values(array_filter($groups, static fn (mixed $group): bool => is_array($group)))
            : [];
    }
}
