<?php

namespace App\Actions\Postsyncer;

use App\Actions\Socialreins\ContinueSplitOnSocialreinsAction;
use App\Contracts\PostsyncerClientContract;
use App\Data\Observability\PublishEventData;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishVideoAggregateJob;
use App\Jobs\PublishVideoGroupJob;
use App\Models\PublishEvent;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\MediaResolution;
use App\Support\Postsyncer\PlanReconciler;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerClientFactory;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishGroup;
use App\Support\Postsyncer\PublishState;
use App\Support\Postsyncer\PublishWaitException;
use App\Support\Postsyncer\VideoPublishPlanner;
use App\Support\Socialreins\SocialreinsConfig;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PublishVideoAction
{
    public function __construct(
        private readonly VideoPublishPlanner $planner,
        // The publish-event seam (D-06). A concrete default keeps direct
        // construction sites (jobs resolve via the container; existing tests
        // construct `new PublishVideoAction(new VideoPublishPlanner(...))`)
        // working unchanged — instrumentation must not change call sites.
        private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
        // ARCH-03 provider seam. A stateless factory default keeps direct
        // `new PublishVideoAction(new VideoPublishPlanner(...))` call sites
        // working unchanged; config is derived from the video's workspace.
        private readonly PostsyncerClientContract $postsyncerClient = new PostsyncerClientFactory,
    ) {}

    /**
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool}  $options
     */
    public function handle(
        Video $video,
        array $options,
        ?string $runToken = null,
        ?string $jobId = null,
        ?int $attempt = null,
    ): void {
        $video->refresh();
        $originalStatus = $video->status;
        $publishError = $video->publish_error;
        $options = $this->normalizeOptions($options);
        $progress = $video->publish_progress;

        // Direct callers may resume the current checkpoint. Legacy queued
        // deliveries are fenced by PublishVideoJob before reaching here.
        $runToken ??= is_string($progress['run_token'] ?? null)
            ? $progress['run_token']
            : (string) Str::uuid();

        // Failure paths can fire before prepareProgress runs, so the
        // correlation id is seeded from the pre-claim progress (resume runs
        // already carry an operation id) and re-derived mid-run below.
        $eventOperationId = $this->eventOperationId($progress);

        // D-03: the same shared guard covers the video path. Config/workspace
        // here are only construction context; the authoritative state is
        // rebuilt from the video's workspace after startRun below.
        $guardWorkspace = $video->workspace ?? new Workspace;
        $state = new PublishState(
            PostsyncerConfig::fromWorkspace($guardWorkspace),
            $guardWorkspace,
            $this->recorder,
        );
        if ($state->alreadySucceeded($video)) {
            return;
        }

        if (! $this->startRun($video, $runToken)) {
            return;
        }

        // D-07: startRun()'s transaction has returned — the claim event is
        // recorded outside it. Observation only: behavior unchanged.
        $this->recorder->record(PublishEventData::claim(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
            jobId: $jobId,
            operationId: $eventOperationId,
            runToken: $runToken,
        ));

        $video->refresh();
        $progress = $video->publish_progress;

        try {
            $video->loadMissing('workspace');
            $this->assertFirstPublish($video);
            $config = PostsyncerConfig::fromWorkspace($video->workspace);
            // D-04: rebuild the shared state from the video's workspace. The
            // video subject has no lease columns, so no lease step ever runs.
            $state = new PublishState($config, $video->workspace, $this->recorder);
            if (! $config->publishEnabled() || ! $config->videoPublishEnabled()) {
                throw new PostsyncerException(PostsyncerConfig::VIDEO_PUBLISH_DISABLED_MESSAGE);
            }
            // ARCH-03: derive the publish client through the injected seam.
            // Config comes from the publishable's workspace, never CurrentWorkspace,
            // so this resolves safely on a queue worker.
            $client = $this->postsyncerClient->forConfig(
                $config,
                PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
                // Provider HTTP outcomes of the publish run become events.
                recorder: $this->recorder,
                workspaceId: $video->workspace_id,
            );
            $groups = $this->planner->plan($video, $config, $options);

            if ($groups === []) {
                throw new PostsyncerException(
                    'No PostSyncer publish groups could be planned for this video.'
                );
            }

            $plan = $this->planMetadata($config, $groups, $options);
            $progress = $this->prepareProgress(
                $video,
                $progress,
                $plan,
                $runToken,
                $publishError,
                $config,
                $groups,
            );
            if ($progress === null) {
                return;
            }
            // Correlation for the remaining events: prepareProgress just
            // wrote the authoritative operation id into the progress.
            $eventOperationId = $this->eventOperationId($progress);
            $this->assertAccountsConfigured($config, $groups);
            $completedGroups = $this->completedGroups($progress);

            if (! $this->allPlannedGroupsCompleted($progress)) {
                foreach ($groups as $index => $group) {
                    // One child owns one group: the extracted per-group body is
                    // shared with handleGroup() so provider logic has one source.
                    if (! $this->publishPlannedGroup(
                        $video,
                        $options,
                        $plan,
                        $config,
                        $client,
                        $state,
                        $index,
                        $group,
                        $runToken,
                        $jobId,
                        $eventOperationId,
                        $progress,
                        $completedGroups,
                    )) {
                        return;
                    }
                }
            }

            $operationComplete = $this->allPlannedGroupsCompleted($progress);
            if (! $operationComplete) {
                throw new PostsyncerException(
                    'PostSyncer publish progress is incomplete. Retry the publish.'
                );
            }

            $publishedGroups = array_map(
                fn (array $completed): array => $this->publicGroup($completed),
                $completedGroups,
            );

            $progress['state'] = 'succeeded';
            $progress['completed_groups'] = $completedGroups;
            $progress['current'] = null;
            // The final transition lives once so the legacy handle() path and
            // the fan-out parent's aggregate() cannot drift apart (D-17).
            $finalized = $this->finalizeSuccess(
                $video,
                $publishedGroups,
                $progress,
                $plan,
                $options,
                $runToken,
            );

            // D-07: recorded AFTER the finalize transaction returned — never
            // inside it. Observation only: publish behavior unchanged.
            if ($finalized) {
                $this->recorder->record(PublishEventData::finalize(
                    workspaceId: $video->workspace_id,
                    publishableType: $video::class,
                    publishableId: (int) $video->getKey(),
                    outcome: 'succeeded',
                    jobId: $jobId,
                    operationId: $eventOperationId,
                    runToken: $runToken,
                ));
            }
        } catch (PublishWaitException $exception) {
            // D-08/D-10/D-14: a surfaced wait is not a publish outcome. Advance
            // the row-backed poll counter and rethrow so the SAME job releases
            // itself with the provider delay. Video has no lease columns.
            $this->handlePublishWait(
                $video,
                $exception,
                $runToken,
                $jobId,
                $attempt,
                $eventOperationId,
                $progress,
            );
        } catch (Throwable $e) {
            $unknownOutcome = $this->recordFailureForRun(
                $video,
                $runToken,
                $originalStatus,
                is_array($progress) ? $progress : null,
                $e,
            );

            if ($unknownOutcome === null) {
                return;
            }

            // Deterministic errors stay in Content Machine. Safe transient
            // failures must reach the queue worker for retry.
            if (! $unknownOutcome
                && ! ($e instanceof PostsyncerException && ! $e->retryable)
                && ! ($e instanceof \InvalidArgumentException)) {
                $this->recordRetryEvent($video, $e, $jobId, $eventOperationId, $runToken, $attempt);

                throw $e;
            }

            // A transient media response must reach the worker's retry policy,
            // but the persisted `uploading` checkpoint prevents that retry from
            // uploading the same asset again after an uncertain response.
            $phase = is_array($progress['current'] ?? null)
                ? ($progress['current']['phase'] ?? null)
                : null;
            if ($phase === 'uploading'
                && (($e instanceof PostsyncerException && $e->retryable)
                    || $e instanceof ConnectionException)
                && ! ($e instanceof PostsyncerException && $e->safeToRetry)) {
                $this->recordRetryEvent($video, $e, $jobId, $eventOperationId, $runToken, $attempt);

                throw $e;
            }

            // Terminal for this run: the failure (failed or uncertain) stays
            // in the record. D-07: recorded AFTER recordFailureForRun()'s
            // transaction returned — never inside it.
            $this->recorder->record(PublishEventData::finalize(
                workspaceId: $video->workspace_id,
                publishableType: $video::class,
                publishableId: (int) $video->getKey(),
                outcome: 'failed',
                jobId: $jobId,
                operationId: $eventOperationId,
                runToken: $runToken,
            ));
        }
    }

    /**
     * The per-group body shared by the legacy serial path and the fan-out
     * child path. Every provider call and checkpoint helper is the existing
     * video one: this is an extraction, not new provider logic. Video keeps its
     * no-lease asymmetry — saveProgressForRun() is called without a lease.
     *
     * @param  array<string, mixed>  $options
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     * @param  array<string, mixed>  $progress
     * @param  list<array<string, mixed>>  $completedGroups
     */
    private function publishPlannedGroup(
        Video $video,
        array $options,
        array $plan,
        PostsyncerConfig $config,
        PostsyncerClientContract $client,
        PublishState $state,
        int $index,
        PublishGroup $group,
        string $runToken,
        ?string $jobId,
        ?string $eventOperationId,
        array &$progress,
        array &$completedGroups,
    ): bool {
        if (! (new PlanReconciler)->assertPlanUnchanged(
            $video,
            $plan,
            $runToken,
            null,
            fn (): array => $this->recomputePlan($video, $options),
        )) {
            return false;
        }
        $groupKey = $this->groupKey($config, $group);
        $idempotencyKey = $this->idempotencyKey(
            (string) $progress['operation_id'],
            $index,
            $groupKey,
        );

        if ($this->completedGroup($completedGroups, $index, $groupKey) !== null) {
            return true;
        }

        $mediaIds = $this->reconciledMediaIdsForGroup($progress, $index, $groupKey);
        if ($mediaIds === null) {
            $mediaIds = [];
            $progress['state'] = 'running';
            $progress['current'] = [
                'index' => $index,
                'group_key' => $groupKey,
                'phase' => $group->mediaUrls !== [] ? 'uploading' : 'creating',
                'idempotency_key' => $idempotencyKey,
                'media_ids' => [],
                'media_urls' => $group->mediaUrls,
            ];
            if (! $state->saveProgressForRun($video, $progress, $runToken)) {
                return false;
            }
            // D-07: recorded after the checkpoint transaction
            // committed — never inside it (D-04 checkpoint).
            $state->recordCheckpointEvent(
                $video,
                $groupKey,
                count($completedGroups),
                $progress,
                $jobId,
                $eventOperationId,
                $runToken,
            );

            if ($group->mediaUrls !== []) {
                $mediaIds = $client->uploadFilesFromUrls(
                    $group->workspaceId,
                    $group->mediaUrls,
                    $idempotencyKey.':media',
                );

                if ($mediaIds === []) {
                    throw new PostsyncerException(
                        'PostSyncer returned no media ids after uploading the video. '
                        .'Refusing to publish this group without video media.'
                    );
                }

                $progress['current']['phase'] = 'creating';
                $progress['current']['media_ids'] = $mediaIds;
                if (! $state->saveProgressForRun($video, $progress, $runToken)) {
                    return false;
                }
                $state->recordCheckpointEvent(
                    $video,
                    $groupKey,
                    count($completedGroups),
                    $progress,
                    $jobId,
                    $eventOperationId,
                    $runToken,
                );
            }
        }

        $video->refresh();
        if (! $this->runTokenMatches($video->publish_progress, $runToken)) {
            return false;
        }

        $body = $this->buildPostBody($config, $group, $mediaIds);
        $progress['state'] = 'running';
        $progress['current'] = [
            'index' => $index,
            'group_key' => $groupKey,
            'phase' => 'creating',
            'idempotency_key' => $idempotencyKey,
            'media_ids' => $mediaIds,
            'media_urls' => $group->mediaUrls,
            'expected_payload' => $body,
        ];
        if (! $state->saveProgressForRun($video, $progress, $runToken)) {
            return false;
        }
        $state->recordCheckpointEvent(
            $video,
            $groupKey,
            count($completedGroups),
            $progress,
            $jobId,
            $eventOperationId,
            $runToken,
        );

        $result = $client->createPost($body, $idempotencyKey.':post');
        $video->refresh();
        if (! $this->runTokenMatches($video->publish_progress, $runToken)) {
            return false;
        }
        $verified = $this->verifyCreatedPost(
            $client,
            $result,
            $config,
            $group,
            $mediaIds,
        );
        $video->refresh();
        if (! $this->runTokenMatches($video->publish_progress, $runToken)) {
            return false;
        }
        $completedGroups[] = $this->formatProgressGroup(
            $group,
            $verified,
            $index,
            $groupKey,
            false,
            $body,
        );
        usort(
            $completedGroups,
            fn (array $left, array $right): int => ((int) $left['index']) <=> ((int) $right['index']),
        );

        // Checkpoint every external create before moving to the next group.
        $progress['completed_groups'] = $completedGroups;
        $progress['current'] = null;
        if (! $state->saveProgressForRun($video, $progress, $runToken)) {
            return false;
        }
        $state->recordCheckpointEvent(
            $video,
            $groupKey,
            count($completedGroups),
            $progress,
            $jobId,
            $eventOperationId,
            $runToken,
        );

        return true;
    }

    /**
     * D-16/D-20: turn a started video run into one child job per planned group.
     *
     * The parent starts and prepares the run exactly like the legacy path,
     * freezes the plan into the checkpoint, creates one row per slot (sequence
     * 1) with its own lease/run token and dispatches exactly one child per row.
     * It never writes the subject's final publish_state (D-17), and video never
     * writes a subject lease column (D-20).
     *
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool}  $options
     */
    public function fanOut(
        Video $video,
        array $options,
        ?string $runToken = null,
        ?string $jobId = null,
        ?int $attempt = null,
    ): void {
        $video->refresh();
        $publishError = $video->publish_error;
        $options = $this->normalizeOptions($options);
        $progress = $video->publish_progress;

        // Direct callers may resume the current checkpoint. Legacy queued
        // deliveries are fenced by PublishVideoJob before reaching here.
        $runToken ??= is_string($progress['run_token'] ?? null)
            ? $progress['run_token']
            : (string) Str::uuid();

        $guardWorkspace = $video->workspace ?? new Workspace;
        $state = new PublishState(
            PostsyncerConfig::fromWorkspace($guardWorkspace),
            $guardWorkspace,
            $this->recorder,
        );
        if ($state->alreadySucceeded($video)) {
            return;
        }

        if (! $this->startRun($video, $runToken)) {
            return;
        }

        // Claim event is recorded after startRun()'s transaction returned.
        $this->recorder->record(PublishEventData::claim(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
            jobId: $jobId,
            runToken: $runToken,
        ));

        $video->refresh();
        $progress = $video->publish_progress;

        try {
            $video->loadMissing('workspace');
            $this->assertFirstPublish($video);
            $config = PostsyncerConfig::fromWorkspace($video->workspace);
            $state = new PublishState($config, $video->workspace, $this->recorder);
            if (! $config->publishEnabled() || ! $config->videoPublishEnabled()) {
                throw new PostsyncerException(PostsyncerConfig::VIDEO_PUBLISH_DISABLED_MESSAGE);
            }

            $groups = $this->planner->plan($video, $config, $options);
            if ($groups === []) {
                throw new PostsyncerException(
                    'No PostSyncer publish groups could be planned for this video.'
                );
            }

            $plan = $this->planMetadata($config, $groups, $options);
            $progress = $this->prepareProgress(
                $video,
                $progress,
                $plan,
                $runToken,
                $publishError,
                $config,
                $groups,
            );
            if ($progress === null) {
                return;
            }
            $eventOperationId = $this->eventOperationId($progress);

            // Freeze the plan on the checkpoint BEFORE any child can run. The
            // children re-plan only to refresh signed media URLs and fail closed
            // on content drift through the existing PlanReconciler guard.
            $progress['plan_hash'] = $plan['hash'];
            $progress['planned_groups'] = $plan['groups'];
            $progress['state'] = 'running';
            $progress['current'] = null;
            if (! $state->saveProgressForRun($video, $progress, $runToken)) {
                return;
            }

            foreach ($plan['groups'] as $planned) {
                $slot = (int) $planned['index'];
                $groupKey = (string) $planned['group_key'];
                $group = $groups[$slot] ?? null;
                // The group row owns its own lease token; the video subject has
                // no lease columns at all (D-20).
                $childLease = (string) Str::uuid();

                $groupProgress = $progress;
                $groupProgress['current'] = [
                    'index' => $slot,
                    'group_key' => $groupKey,
                    'phase' => $group instanceof PublishGroup && $group->mediaUrls !== []
                        ? 'uploading'
                        : 'creating',
                    'idempotency_key' => $this->idempotencyKey(
                        (string) $progress['operation_id'],
                        $slot,
                        $groupKey,
                    ),
                    'media_ids' => [],
                    'media_urls' => $group instanceof PublishGroup ? $group->mediaUrls : [],
                ];

                if (! PublishState::saveGroupCheckpoint(
                    $video,
                    $slot,
                    1,
                    'postsyncer',
                    $groupProgress,
                    $runToken,
                    $childLease,
                )) {
                    return;
                }

                $data = new PublishGroupData(
                    subjectType: 'video',
                    subjectId: (int) $video->getKey(),
                    slot: $slot,
                    sequence: 1,
                    provider: 'postsyncer',
                    groupKey: $groupKey,
                    runToken: $runToken,
                    leaseToken: $childLease,
                    plannedGroups: $plan['groups'],
                    options: $options,
                    operationId: $eventOperationId,
                );

                dispatch(new PublishVideoGroupJob($video, $data, $data->operationId, $childLease));
            }

            // D-16/D-17: the parent continuation. Delayed so the children get
            // a head start; ShouldBeUnique collapses this dispatch with every
            // settled child's re-dispatch into one effective aggregation.
            dispatch(
                (new PublishVideoAggregateJob(
                    $video,
                    $runToken,
                    $options,
                    $eventOperationId,
                ))->delay(now()->addSeconds(PublishVideoAggregateJob::INITIAL_DELAY_SECONDS))
            );
        } catch (PublishWaitException $exception) {
            // Planning/checkpointing never waits today, but keep the same
            // same-job release seam as the legacy path if one surfaces (D-08).
            $this->handlePublishWait(
                $video,
                $exception,
                $runToken,
                $jobId,
                $attempt,
                $eventOperationId ?? $this->eventOperationId($video->publish_progress),
                is_array($video->publish_progress) ? $video->publish_progress : null,
            );
        }
    }

    /**
     * D-16/D-20: the child entry point for exactly one planned video group. It
     * runs the same per-group body the legacy serial loop uses and settles ONLY
     * its own checkpoint row. It never finalizes the subject (D-17).
     */
    public function handleGroup(
        Video $video,
        PublishGroupData $data,
        ?string $jobId = null,
        ?int $attempt = null,
    ): void {
        $video->refresh();
        $options = $this->normalizeOptions($data->options);
        $progress = $video->publish_progress;

        // A stale or hijacked child delivery cannot touch the subject at all.
        // The child's own lease token gates its group row below; it is NOT the
        // subject's lease, which does not exist on the video path (D-20).
        if (! is_array($progress) || ! $this->runTokenMatches($progress, $data->runToken)) {
            return;
        }

        $eventOperationId = $this->eventOperationId($progress) ?? $data->operationId;

        try {
            $video->loadMissing('workspace');
            $config = PostsyncerConfig::fromWorkspace($video->workspace);
            $state = new PublishState($config, $video->workspace, $this->recorder);
            if (! $config->publishEnabled() || ! $config->videoPublishEnabled()) {
                throw new PostsyncerException(PostsyncerConfig::VIDEO_PUBLISH_DISABLED_MESSAGE);
            }

            // D-05: never hand a group to the provider when its checkpoint row
            // is missing, partial or corrupt. The validator records one
            // correlated event; stopping here leaves publish_state untouched.
            try {
                $state->assertGroupRowsForRun(
                    $video,
                    $progress,
                    $jobId,
                    $eventOperationId,
                    $data->runToken,
                    requirePayloadHash: false,
                );
            } catch (PostsyncerException) {
                return;
            }

            $client = $this->postsyncerClient->forConfig(
                $config,
                PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
                recorder: $this->recorder,
                workspaceId: $video->workspace_id,
            );
            $groups = $this->planner->plan($video, $config, $options);
            $plan = $this->planMetadata($config, $groups, $options);
            $group = $groups[$data->slot] ?? null;

            if (! $group instanceof PublishGroup
                || $this->groupKey($config, $group) !== $data->groupKey) {
                throw new PostsyncerException(
                    'The per-group publish plan no longer matches its child job.'
                );
            }

            $completedGroups = $this->completedGroups($progress);
            if (! $this->publishPlannedGroup(
                $video,
                $options,
                $plan,
                $config,
                $client,
                $state,
                $data->slot,
                $group,
                $data->runToken,
                $jobId,
                $eventOperationId,
                $progress,
                $completedGroups,
            )) {
                return;
            }

            $completed = $this->completedGroup($completedGroups, $data->slot, $data->groupKey);
            if ($completed === null) {
                return;
            }

            // Tokens are hash_equals-checked inside PublishState before any
            // row mutation: a stale sibling can never mark this slot done.
            $settled = PublishState::completeGroupCheckpoint(
                $video,
                $data->slot,
                $data->sequence,
                $data->provider,
                $data->runToken,
                $data->leaseToken,
                $completed,
            );

            // D-16/D-17: a settled child pokes the parent continuation. The
            // job is unique per subject + run token, so concurrent siblings
            // collapse into one effective aggregation.
            if ($settled) {
                dispatch(new PublishVideoAggregateJob(
                    $video,
                    $data->runToken,
                    $options,
                    $eventOperationId,
                ));
            }
        } catch (PublishWaitException $exception) {
            // Reuse the 03-06 video wait catch unchanged: the row counter is
            // authoritative and the child job owns the release (no new wait job).
            $this->handlePublishWait(
                $video,
                $exception,
                $data->runToken,
                $jobId,
                $attempt,
                $eventOperationId,
                $progress,
            );
        }
    }

    /**
     * D-17/D-20: the parent-only final transition. All workspace-scoped video
     * group rows are read under one query and the existing
     * allPlannedGroupsCompleted() predicate decides whether every group settled.
     * Finalization is order-independent and happens exactly once; a failed or
     * uncertain child never produces a partial public state (D-18).
     *
     * @param  array<string, mixed>  $progress
     * @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool}  $options
     */
    public function aggregate(
        Video $video,
        array $progress,
        array $options = [],
        ?string $runToken = null,
        ?string $operationId = null,
        ?string $jobId = null,
        ?int $attempt = null,
    ): void {
        $video->refresh();
        $options = $this->normalizeOptions($options);
        $runToken ??= is_string($progress['run_token'] ?? null)
            ? $progress['run_token']
            : null;

        if ($runToken === null || ! $this->runTokenMatches($progress, $runToken)) {
            return;
        }

        // D-17/T-3-10: one locked snapshot of EVERY sibling row decides the
        // outcome. Video has no subject lease, but the parent is still the sole
        // final-state writer; no child or counter can emit a partial state.
        $aggregated = DB::transaction(function () use (
            $video, $progress, $options, $runToken,
        ): array {
            $rows = DB::table('publish_groups')
                ->where('workspace_id', (int) $video->workspace_id)
                ->where('subject_type', 'video')
                ->where('subject_id', (int) $video->getKey())
                ->where('provider', 'postsyncer')
                ->where('run_token', $runToken)
                ->orderBy('slot')
                ->lockForUpdate()
                ->get();

            $rowsCompleted = [];
            $blockedReason = null;
            foreach ($rows as $row) {
                // D-18: an unfinished, failed or uncertain row can never flip
                // the subject. There is no `partial` state to fall back to.
                if ($row->state !== 'succeeded') {
                    $blockedReason = 'group_not_succeeded:'.(string) $row->state;
                    break;
                }

                $payload = json_decode((string) $row->request, true);
                if (! is_array($payload)) {
                    $blockedReason = 'group_payload_invalid';
                    break;
                }

                $rowsCompleted[] = $payload;
            }

            $plannedGroups = $progress['planned_groups'] ?? [];
            $plannedGroups = is_array($plannedGroups) ? $plannedGroups : [];

            // Zero planned groups is a boundary, not a failure: no child was
            // dispatched, so there is nothing to finalize or report.
            if ($rows->isEmpty() && $plannedGroups === []) {
                return ['finalized' => false, 'reason' => null];
            }

            if ($rows->isEmpty()) {
                $blockedReason ??= 'groups_missing';
            }

            if ($blockedReason === null) {
                $derived = $progress;
                $derived['planned_groups'] = $plannedGroups;
                $derived['completed_groups'] = $rowsCompleted;
                $derived['current'] = null;

                if (! $this->allPlannedGroupsCompleted($derived)) {
                    $blockedReason = 'planned_groups_incomplete';
                }
            }

            if ($blockedReason !== null) {
                return ['finalized' => false, 'reason' => $blockedReason];
            }

            // Derive the public groups from the LOCKED rows, not the JSON
            // mirror: which child settled last must not change the outcome.
            $progress['state'] = 'succeeded';
            $progress['completed_groups'] = $rowsCompleted;
            $progress['current'] = null;

            $publishedGroups = array_map(
                fn (array $completed): array => $this->publicGroup($completed),
                $rowsCompleted,
            );

            // Reconcile against the plan frozen by fanOut(), not a fresh re-plan:
            // aggregation must be order-independent and drift-fenced like handle().
            $frozen = $progress['planned_groups'] ?? null;
            if (! is_array($frozen)) {
                return ['finalized' => false, 'reason' => 'frozen_plan_invalid'];
            }
            $frozenGroups = [];
            foreach ($frozen as $planned) {
                if (! is_array($planned)
                    || ! is_int($planned['index'] ?? null)
                    || ! is_string($planned['group_key'] ?? null)) {
                    return ['finalized' => false, 'reason' => 'frozen_plan_invalid'];
                }
                $frozenGroups[] = [
                    'index' => $planned['index'],
                    'group_key' => $planned['group_key'],
                ];
            }

            $plan = [
                'hash' => (string) ($progress['plan_hash'] ?? ''),
                'groups' => $frozenGroups,
                'options' => $options,
            ];
            $finalized = $this->finalizeSuccess(
                $video,
                $publishedGroups,
                $progress,
                $plan,
                $options,
                $runToken,
            );

            if (! $finalized) {
                throw new PostsyncerException(
                    'The publish could not be finalized because its approval or cancellation state changed.'
                );
            }

            return ['finalized' => true, 'reason' => null];
        });

        // D-07/D-18: the recorder runs ONLY after the transaction returned. A
        // blocked sibling emits exactly one correlated outcome event and never
        // flips the public state; successful rows stay private in the table.
        if (! $aggregated['finalized']) {
            if ($aggregated['reason'] !== null
                && ! $this->aggregateOutcomeRecorded($video, $runToken)) {
                $this->recorder->record(new PublishEventData(
                    workspaceId: $video->workspace_id,
                    publishableType: $video::class,
                    publishableId: (int) $video->getKey(),
                    stage: 'outcome',
                    jobId: $jobId,
                    operationId: $this->eventOperationId($progress) ?? $operationId,
                    runToken: $runToken,
                    provider: 'postsyncer',
                    payload: [
                        'outcome' => 'not_succeeded',
                        'reason' => $aggregated['reason'],
                    ],
                ));
            }

            return;
        }

        $this->recorder->record(PublishEventData::finalize(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
            outcome: 'succeeded',
            jobId: $jobId,
            operationId: $this->eventOperationId($progress) ?? $operationId,
            runToken: $runToken,
        ));
    }

    /**
     * The single final-state writer shared by the legacy handle() path and the
     * fan-out parent's aggregate() (D-17). Video merges its published groups
     * into the existing `postsyncer` attribute; it writes no lease column.
     *
     * @param  list<array<string, mixed>>  $publishedGroups
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $options
     */
    private function finalizeSuccess(
        Video $video,
        array $publishedGroups,
        array $progress,
        array $plan,
        array $options,
        string $runToken,
    ): bool {
        return DB::transaction(function () use (
            $video,
            $options,
            $plan,
            $publishedGroups,
            $progress,
            $runToken,
        ): bool {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            if (! $this->runTokenMatches($lockedVideo->publish_progress, $runToken)) {
                return false;
            }

            if (! $lockedVideo->isPublishInProgress()) {
                throw new PostsyncerException(
                    'The video publish state changed before finalization. Retry the publish.'
                );
            }

            $lockedVideo->loadMissing('workspace');
            $latestConfig = PostsyncerConfig::fromWorkspace($lockedVideo->workspace);
            $latestGroups = $this->planner->plan($lockedVideo, $latestConfig, $options);
            $latestPlan = $this->planMetadata($latestConfig, $latestGroups, $options);

            if (! PlanReconciler::planHashesMatch($latestPlan, $plan)
                || $latestPlan['groups'] !== $plan['groups']) {
                throw new PostsyncerException(
                    'The video changed while the PostSyncer publish was running. '
                    .'The external groups were not finalized in Content Machine.'
                );
            }

            $lockedVideo->forceFill([
                'postsyncer' => array_merge($lockedVideo->postsyncer ?? [], ['groups' => $publishedGroups]),
                'status' => $this->hasScheduledCompletedGroup($publishedGroups) ? 'scheduled' : 'posted',
                'publish_state' => 'succeeded',
                'publish_error' => null,
                'publish_progress' => $progress,
            ])->save();
            app(ContinueSplitOnSocialreinsAction::class)->handle($lockedVideo);

            return true;
        });
    }

    /**
     * D-07/D-18: a blocked sibling is reported once per run. The aggregate
     * continuation can be delivered more than once (a released copy plus a
     * child's re-dispatch), so the correlated not_succeeded outcome is
     * deduplicated rather than duplicated.
     */
    private function aggregateOutcomeRecorded(Video $video, string $runToken): bool
    {
        return PublishEvent::query()
            ->where('publishable_type', $video::class)
            ->where('publishable_id', $video->getKey())
            ->where('stage', 'outcome')
            ->where('run_token', $runToken)
            ->get()
            ->contains(static fn (PublishEvent $event): bool => is_array($event->payload)
                && ($event->payload['outcome'] ?? null) === 'not_succeeded');
    }

    /**
     * D-08/D-10/D-14: advance the authoritative poll counter for the waiting
     * video group and rethrow below the cap. The SAME job re-releases with the
     * provider delay; at the cap only the group row becomes uncertain and the
     * subject's publish_state is never flipped (D-11).
     *
     * @param  array<string, mixed>|null  $progress
     */
    private function handlePublishWait(
        Video $video,
        PublishWaitException $exception,
        string $runToken,
        ?string $jobId,
        ?int $attempt,
        ?string $eventOperationId,
        ?array $progress,
    ): void {
        $current = is_array($progress) ? ($progress['current'] ?? null) : null;
        $slot = is_array($current) && is_int($current['index'] ?? null)
            ? $current['index']
            : $exception->slot;

        if ($slot === null) {
            // No waiting group to count yet: the job still owns the release.
            $this->recordWaitRetryEvent($video, $exception, $jobId, $eventOperationId, $runToken, $attempt);

            throw $exception;
        }

        $workspace = $video->workspace ?? new Workspace;
        $state = new PublishState(
            PostsyncerConfig::fromWorkspace($workspace),
            $workspace,
            $this->recorder,
        );

        // Video has no lease columns: the row's run token is the only fence.
        $sequence = PublishState::latestSequence($video, $slot) ?? 1;
        $pollAttempt = $state->incrementPollAttempt(
            $video,
            $slot,
            $sequence,
            $runToken,
            null,
            $attempt,
        );

        if ($pollAttempt > PublishState::pollAttemptCap()) {
            $state->markCheckpointUncertain($video, $slot, $sequence, $runToken);
            $this->recorder->record(new PublishEventData(
                workspaceId: $video->workspace_id,
                publishableType: $video::class,
                publishableId: (int) $video->getKey(),
                stage: 'outcome',
                jobId: $jobId,
                operationId: $eventOperationId,
                runToken: $runToken,
                provider: 'postsyncer',
                payload: [
                    'outcome' => 'uncertain',
                    'reason' => 'poll_cap_reached',
                    'poll_attempt' => $pollAttempt,
                ],
            ));

            return;
        }

        $this->recordWaitRetryEvent($video, $exception, $jobId, $eventOperationId, $runToken, $attempt);

        throw $exception;
    }

    /**
     * One correlated retry event for a surfaced video wait. The payload carries
     * only the exception class, worker attempt and whole-second delay — no
     * provider message or response body (T-3-11).
     */
    private function recordWaitRetryEvent(
        Video $video,
        PublishWaitException $exception,
        ?string $jobId,
        ?string $operationId,
        string $runToken,
        ?int $attempt,
    ): void {
        $this->recorder->record(new PublishEventData(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
            stage: 'retry',
            jobId: $jobId,
            operationId: $operationId,
            runToken: $runToken,
            provider: 'postsyncer',
            payload: [
                'reason' => class_basename($exception),
                'attempt' => $attempt,
                'delay_seconds' => $exception->delaySeconds,
            ],
        ));
    }

    /**
     * Reconcile the current group after a create response was lost. The
     * operator supplies the PostSyncer id after verifying it in PostSyncer;
     * this method verifies the id belongs to the expected workspace and
     * payload before checkpointing it.
     */
    public function reconcile(
        Video $video,
        int|string $postsyncerPostId,
        bool $confirmFailed = false,
    ): void {
        if (! $this->hasNumericPostId($postsyncerPostId)) {
            throw new PostsyncerException('A PostSyncer post id is required for reconciliation.');
        }

        $video->refresh();
        $progress = $video->publish_progress;

        if (! is_array($progress)) {
            throw new PostsyncerException('This video has no PostSyncer progress to reconcile.');
        }

        $this->assertProgressShape($progress);

        if (($progress['state'] ?? null) !== 'uncertain'
            || ! is_array($progress['current'] ?? null)
            || ($progress['current']['phase'] ?? null) !== 'creating') {
            throw new PostsyncerException(
                'This video does not have an uncertain PostSyncer create to reconcile.'
            );
        }

        $current = $progress['current'];
        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);
        $options = $progress['options'];
        $groups = $this->planner->plan($video, $config, $options);
        $index = $current['index'];
        $group = $groups[$index] ?? null;

        if (! $group instanceof PublishGroup
            || $this->groupKey($config, $group) !== $current['group_key']) {
            throw new PostsyncerException(
                'The PostSyncer reconciliation group no longer matches the video publish plan.'
            );
        }

        $client = $this->postsyncerClient->forConfig($config, 0, recorder: $this->recorder, workspaceId: $video->workspace_id);
        $remote = $this->normalizePostResponse($client->getPostWithAccountDetails($postsyncerPostId));
        $this->assertReconciledPost(
            $remote,
            $config,
            $group,
            $current['media_ids'],
            $postsyncerPostId,
            $confirmFailed,
        );

        DB::transaction(function () use (
            $video,
            $progress,
            $current,
            $remote,
            $index,
            $postsyncerPostId,
            $confirmFailed,
        ): void {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $latestProgress = $lockedVideo->publish_progress;

            if (! is_array($latestProgress)
                || ($latestProgress['operation_id'] ?? null) !== ($progress['operation_id'] ?? null)
                || ($latestProgress['state'] ?? null) !== 'uncertain'
                || ($latestProgress['current']['index'] ?? null) !== $current['index']
                || ($latestProgress['current']['group_key'] ?? null) !== $current['group_key']) {
                throw new PostsyncerException(
                    'The PostSyncer progress changed while video reconciliation was running.'
                );
            }

            $lockedVideo->loadMissing('workspace');
            $latestConfig = PostsyncerConfig::fromWorkspace($lockedVideo->workspace);
            $latestGroups = $this->planner->plan($lockedVideo, $latestConfig, $latestProgress['options']);
            $latestGroup = $latestGroups[$current['index']] ?? null;

            if (! $latestGroup instanceof PublishGroup
                || $this->groupKey($latestConfig, $latestGroup) !== $current['group_key']) {
                throw new PostsyncerException(
                    'The video or PostSyncer settings changed while reconciliation was running.'
                );
            }

            $this->assertReconciledPost(
                $remote,
                $latestConfig,
                $latestGroup,
                $current['media_ids'],
                $postsyncerPostId,
                $confirmFailed,
            );

            $reconciledGroup = $this->formatProgressGroup(
                $latestGroup,
                $remote,
                $index,
                $current['group_key'],
                $confirmFailed && strtoupper((string) ($remote['status'] ?? '')) === 'FAILED',
                $this->buildPostBody($latestConfig, $latestGroup, $current['media_ids']),
            );
            $completedGroups = $this->upsertCompletedGroup(
                $this->completedGroups($latestProgress),
                $reconciledGroup,
            );
            usort(
                $completedGroups,
                fn (array $left, array $right): int => ((int) $left['index']) <=> ((int) $right['index']),
            );

            $latestProgress['completed_groups'] = $completedGroups;
            $latestProgress['current'] = null;
            $latestProgress['state'] = 'failed';
            $lockedVideo->forceFill([
                'publish_state' => 'failed',
                'publish_error' => 'PostSyncer post '.(string) $postsyncerPostId
                    .' reconciled. Retry to continue the publish.',
                'publish_progress' => $latestProgress,
            ])->save();
        });

        $video->refresh();
    }

    /**
     * Checkpoint media ids after an upload response was lost. PostSyncer does
     * not expose an idempotency key for media imports, so retrying the upload
     * is not safe until an operator supplies the ids already present there.
     *
     * @param  list<int|string>  $mediaIds
     */
    public function reconcileMedia(Video $video, array $mediaIds): void
    {
        $video->refresh();
        $progress = $video->publish_progress;

        if (! is_array($progress)) {
            throw new PostsyncerException('This video has no PostSyncer progress to reconcile.');
        }

        $this->assertProgressShape($progress);
        $current = $progress['current'] ?? null;

        if (($progress['state'] ?? null) !== 'uncertain'
            || ! is_array($current)
            || ($current['phase'] ?? null) !== 'uploading') {
            throw new PostsyncerException(
                'This video does not have an uncertain PostSyncer media upload to reconcile.'
            );
        }

        $expectedCount = is_array($current['media_urls'] ?? null)
            ? count($current['media_urls'])
            : 0;
        $normalized = $this->normalizeMediaIds($mediaIds);

        if ($expectedCount === 0 || count($normalized) !== $expectedCount) {
            throw new PostsyncerException(
                "Supply exactly {$expectedCount} PostSyncer media ids in upload order."
            );
        }

        DB::transaction(function () use ($video, $progress, $current, $normalized): void {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $latestProgress = $lockedVideo->publish_progress;

            if (! is_array($latestProgress)
                || ($latestProgress['operation_id'] ?? null) !== ($progress['operation_id'] ?? null)
                || ($latestProgress['state'] ?? null) !== 'uncertain'
                || ($latestProgress['current']['index'] ?? null) !== $current['index']
                || ($latestProgress['current']['group_key'] ?? null) !== $current['group_key']
                || ($latestProgress['current']['phase'] ?? null) !== 'uploading') {
                throw new PostsyncerException(
                    'The PostSyncer progress changed while media reconciliation was running.'
                );
            }

            $latestProgress['current']['phase'] = 'retryable';
            $latestProgress['current']['media_ids'] = $normalized;
            $latestProgress['state'] = 'failed';
            $lockedVideo->forceFill([
                'publish_state' => 'failed',
                'publish_error' => 'PostSyncer media upload reconciled. Retry the publish to create the post.',
                'publish_progress' => $latestProgress,
            ])->save();
        });

        $video->refresh();
    }

    /**
     * Mark an uncertain create as absent after an operator verified that
     * PostSyncer created no matching post. Keep the registered media ids and
     * the stored options so the next retry creates the post without uploading
     * the media again.
     */
    public function reconcileCreateAbsent(Video $video): void
    {
        $video->refresh();
        $progress = $video->publish_progress;

        if (! is_array($progress)) {
            throw new PostsyncerException('This video has no PostSyncer progress to reconcile.');
        }

        $this->assertProgressShape($progress);
        $current = $progress['current'] ?? null;

        if (($progress['state'] ?? null) !== 'uncertain'
            || ! is_array($current)
            || ($current['phase'] ?? null) !== 'creating') {
            throw new PostsyncerException(
                'This video does not have an uncertain PostSyncer create to reconcile.'
            );
        }

        if ($this->hasRecordedPostId($video, $progress)) {
            throw new PostsyncerException(
                'This video already has a PostSyncer post id. Reconcile that post instead of marking the create absent.'
            );
        }

        if (! is_array($current['expected_payload'] ?? null)) {
            throw new PostsyncerException(
                'This video has no saved PostSyncer create payload to retry safely.'
            );
        }

        $normalizedMediaIds = $this->normalizeMediaIds($current['media_ids'] ?? []);

        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);
        $options = $progress['options'];
        $groups = $this->planner->plan($video, $config, $options);
        $plan = $this->planMetadata($config, $groups, $options);
        $index = $current['index'];
        $group = $groups[$index] ?? null;

        if (! PlanReconciler::planHashMatches($progress, $plan)
            || ! PlanReconciler::planGroupsMatch($progress, $plan)) {
            throw new PostsyncerException(
                'The stored PostSyncer plan no longer matches this video. Reconcile it before retrying.'
            );
        }

        if (! $group instanceof PublishGroup
            || ($current['group_key'] ?? null) !== $this->groupKey($config, $group)
            || (is_array($current['media_urls'] ?? null)
                && MediaResolution::canonicalUrls($current['media_urls'])
                    !== MediaResolution::canonicalUrls($group->mediaUrls))) {
            throw new PostsyncerException(
                'The PostSyncer create checkpoint no longer matches this publish plan.'
            );
        }

        $checkpointHasMedia = is_array($current['media_urls'] ?? null) && $current['media_urls'] !== [];

        if ($normalizedMediaIds === [] && ($group->mediaUrls !== [] || $checkpointHasMedia)) {
            // An empty retryable checkpoint would be treated as a text-only
            // create, so refuse until the registered media ids are known.
            throw new PostsyncerException(
                'This video create has no registered PostSyncer media ids. Reconcile the media upload first.'
            );
        }

        DB::transaction(function () use ($video, $progress, $current, $normalizedMediaIds): void {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $latestProgress = $lockedVideo->publish_progress;

            if (! is_array($latestProgress)
                || ($latestProgress['operation_id'] ?? null) !== ($progress['operation_id'] ?? null)
                || ($latestProgress['state'] ?? null) !== 'uncertain'
                || ($latestProgress['current']['index'] ?? null) !== $current['index']
                || ($latestProgress['current']['group_key'] ?? null) !== $current['group_key']
                || ($latestProgress['current']['phase'] ?? null) !== 'creating'
                || array_map('strval', $latestProgress['current']['media_ids'] ?? [])
                    !== $normalizedMediaIds) {
                throw new PostsyncerException(
                    'The PostSyncer progress changed while create reconciliation was running.'
                );
            }

            $latestProgress['current']['phase'] = 'retryable';
            $latestProgress['current']['media_ids'] = $normalizedMediaIds;
            $latestProgress['state'] = 'failed';
            $latestProgress['create_recovery'] = [
                'mode' => 'operator_confirmed_absent',
                'confirmed_at' => now()->toISOString(),
                'media_count' => count($normalizedMediaIds),
            ];

            $lockedVideo->forceFill([
                'publish_state' => 'failed',
                'publish_error' => 'PostSyncer create was verified absent. Retry the publish to create it with the existing media.',
                'publish_progress' => $latestProgress,
            ])->save();
        });

        $video->refresh();
    }

    /**
     * Reset an uncertain media upload after an operator verified that
     * PostSyncer kept no media from it. No media ids were checkpointed, so the
     * next publish attempt uploads the video again from its URLs.
     */
    public function reconcileMediaAbsent(Video $video): void
    {
        $video->refresh();
        $progress = $video->publish_progress;

        if (! is_array($progress)) {
            throw new PostsyncerException('This video has no PostSyncer progress to reconcile.');
        }

        $this->assertProgressShape($progress);
        $current = $progress['current'] ?? null;

        if (($progress['state'] ?? null) !== 'uncertain'
            || ! is_array($current)
            || ($current['phase'] ?? null) !== 'uploading') {
            throw new PostsyncerException(
                'This video does not have an uncertain PostSyncer media upload to reconcile.'
            );
        }

        if (($current['media_ids'] ?? null) !== []) {
            throw new PostsyncerException(
                'This video has checkpointed PostSyncer media ids. Reconcile those ids instead.'
            );
        }

        if ($this->hasRecordedPostId($video, $progress)) {
            throw new PostsyncerException(
                'This video already has a PostSyncer post id. Reconcile that post instead of resetting the media upload.'
            );
        }

        if (! is_array($current['media_urls'] ?? null)
            || $current['media_urls'] === []
            || count(array_filter(
                $current['media_urls'],
                static fn (mixed $url): bool => is_string($url) && trim($url) !== '',
            )) !== count($current['media_urls'])) {
            throw new PostsyncerException(
                'This video has no valid media-upload URLs to retry safely.'
            );
        }

        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);
        $options = $progress['options'];
        $groups = $this->planner->plan($video, $config, $options);
        $plan = $this->planMetadata($config, $groups, $options);
        $index = $current['index'];
        $group = $groups[$index] ?? null;

        if (! PlanReconciler::planHashMatches($progress, $plan)
            || ! PlanReconciler::planGroupsMatch($progress, $plan)) {
            throw new PostsyncerException(
                'The stored PostSyncer plan no longer matches this video. Reconcile it before retrying.'
            );
        }

        if (! $group instanceof PublishGroup
            || ($current['group_key'] ?? null) !== $this->groupKey($config, $group)
            || MediaResolution::canonicalUrls($current['media_urls'])
                !== MediaResolution::canonicalUrls($group->mediaUrls)) {
            throw new PostsyncerException(
                'The PostSyncer media-upload checkpoint no longer matches this publish plan.'
            );
        }

        DB::transaction(function () use ($video, $progress, $current): void {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $latestProgress = $lockedVideo->publish_progress;

            if (! is_array($latestProgress)
                || ($latestProgress['operation_id'] ?? null) !== ($progress['operation_id'] ?? null)
                || ($latestProgress['state'] ?? null) !== 'uncertain'
                || ($latestProgress['current']['index'] ?? null) !== $current['index']
                || ($latestProgress['current']['group_key'] ?? null) !== $current['group_key']
                || ($latestProgress['current']['phase'] ?? null) !== 'uploading'
                || ($latestProgress['current']['media_ids'] ?? null) !== []) {
                throw new PostsyncerException(
                    'The PostSyncer progress changed while media reconciliation was running.'
                );
            }

            $latestProgress['current'] = null;
            $latestProgress['state'] = 'failed';
            $latestProgress['media_upload_recovery'] = [
                'mode' => 'operator_confirmed_absent',
                'confirmed_at' => now()->toISOString(),
                'media_count' => count($current['media_urls']),
            ];

            $lockedVideo->forceFill([
                'publish_state' => 'failed',
                'publish_error' => 'PostSyncer media upload was verified absent. Retry the publish to upload it again.',
                'publish_progress' => $latestProgress,
            ])->save();
        });

        $video->refresh();
    }

    /**
     * Recover an operation whose local content or settings drifted after all
     * of its external groups were created. This is deliberately separate from
     * normal retry: the operator is accepting the persisted old payload.
     */
    public function recoverPlanDrift(Video $video, bool $confirmFailed = false): void
    {
        $video->refresh();
        $progress = $video->publish_progress;

        if (! is_array($progress)) {
            throw new PostsyncerException('This video has no PostSyncer progress to recover.');
        }

        $this->assertProgressShape($progress);

        if (($progress['state'] ?? null) !== 'failed'
            || ($progress['current'] ?? null) !== null
            || $this->completedGroups($progress) === []) {
            throw new PostsyncerException(
                'This video does not have a fully checkpointed PostSyncer operation with plan drift.'
            );
        }

        $storedHash = $progress['plan_hash'] ?? null;
        $storedGroups = $progress['planned_groups'] ?? null;
        if (! is_string($storedHash)
            || ! is_array($storedGroups)
            || ! array_is_list($storedGroups)
            || $storedGroups === []) {
            throw new PostsyncerException(
                'This video has no recoverable PostSyncer plan metadata.'
            );
        }

        /** @var list<array{index: int, group_key: string}> $storedGroups */
        $this->assertCompletedGroupsBelongToPlan($progress, $storedGroups);

        if (! $this->allPlannedGroupsCompleted($progress)) {
            throw new PostsyncerException(
                'This video has unfinished PostSyncer groups. Plan drift cannot be recovered safely; clean up the created groups before starting a new publish.'
            );
        }

        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);
        $currentPlan = $this->planMetadata(
            $config,
            $this->planner->plan($video, $config, $progress['options']),
            $progress['options'],
        );

        if (PlanReconciler::planHashMatches($progress, $currentPlan)
            && PlanReconciler::planGroupsMatch($progress, $currentPlan)) {
            throw new PostsyncerException('The PostSyncer publish plan has not drifted.');
        }

        $completedGroups = $this->completedGroups($progress);
        $client = $this->postsyncerClient->forConfig($config, 0, recorder: $this->recorder, workspaceId: $video->workspace_id);

        foreach ($storedGroups as $planned) {
            $index = $planned['index'];
            $groupKey = $planned['group_key'];
            $completed = $this->completedGroup($completedGroups, $index, $groupKey);

            if ($completed === null || ! is_array($completed['expected_payload'] ?? null)) {
                throw new PostsyncerException(
                    'This video is missing the payload snapshot required for plan-drift recovery.'
                );
            }

            $expectedPayload = $completed['expected_payload'];
            $snapshotGroup = $this->publishGroupFromSnapshot($completed, $expectedPayload);
            $remote = $this->normalizePostResponse($client->getPostWithAccountDetails($completed['post_id']));
            $this->assertReconciledPost(
                $remote,
                $config,
                $snapshotGroup,
                [],
                $completed['post_id'],
                $confirmFailed || ($completed['operator_confirmed'] ?? false) === true,
                $expectedPayload,
            );
        }

        $publishedGroups = array_map(
            fn (array $completed): array => $this->publicGroup($completed),
            $completedGroups,
        );
        $progress['state'] = 'succeeded';
        $progress['current'] = null;
        $progress['plan_drift_recovered'] = true;

        DB::transaction(function () use (
            $video,
            $progress,
            $completedGroups,
            $publishedGroups,
            $currentPlan,
        ): void {
            Workspace::query()
                ->whereKey($video->workspace_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $latestProgress = $lockedVideo->publish_progress;

            if (! is_array($latestProgress)
                || ($latestProgress['operation_id'] ?? null) !== ($progress['operation_id'] ?? null)
                || ($latestProgress['state'] ?? null) !== 'failed'
                || ($latestProgress['current'] ?? null) !== null
                || $this->completedGroups($latestProgress) !== $completedGroups) {
                throw new PostsyncerException(
                    'The video publish progress changed while plan-drift recovery was running.'
                );
            }

            $lockedVideo->loadMissing('workspace');
            $latestConfig = PostsyncerConfig::fromWorkspace($lockedVideo->workspace);
            $latestPlan = $this->planMetadata(
                $latestConfig,
                $this->planner->plan($lockedVideo, $latestConfig, $latestProgress['options']),
                $latestProgress['options'],
            );
            if (! PlanReconciler::planHashesMatch($latestPlan, $currentPlan)
                || $latestPlan['groups'] !== $currentPlan['groups']) {
                throw new PostsyncerException(
                    'The video changed while plan-drift recovery was running.'
                );
            }

            $lockedVideo->forceFill([
                'postsyncer' => array_merge($lockedVideo->postsyncer ?? [], ['groups' => $publishedGroups]),
                'status' => $this->hasScheduledCompletedGroup($publishedGroups) ? 'scheduled' : 'posted',
                'publish_state' => 'succeeded',
                'publish_error' => null,
                'publish_progress' => $progress,
            ])->save();
            app(ContinueSplitOnSocialreinsAction::class)->handle($lockedVideo);
        });

        $video->refresh();
    }

    /**
     * @param  list<int|string>  $mediaIds
     * @return array<string, mixed>
     */
    private function buildPostBody(PostsyncerConfig $config, PublishGroup $group, array $mediaIds): array
    {
        $langConfig = $config->language($group->language);
        $platformAccounts = $langConfig['platforms'];

        $videoMediaId = $mediaIds[0] ?? null;
        $coverMediaId = $mediaIds[1] ?? null;

        $content = [
            'text' => $this->defaultCaption($group),
            'media' => $videoMediaId !== null ? [$videoMediaId] : [],
        ];

        if ($coverMediaId !== null) {
            $content['cover_image'] = ['thumbnail' => $coverMediaId];
        }

        $body = [
            'workspace_id' => $group->workspaceId,
            'content' => [$content],
            'accounts' => $this->buildAccounts($platformAccounts, $group),
            'schedule_type' => $group->publishNow ? 'publish_now' : 'schedule',
        ];

        if (! $group->publishNow && $group->when !== null) {
            $body['schedule_for'] = [
                'date' => $group->when->format('Y-m-d'),
                'time' => $group->when->format('H:i'),
                'timezone' => $group->when->timezoneName,
            ];
        }

        return $body;
    }

    /**
     * Validate all account mappings before any media is registered remotely.
     * The progress checkpoint is already persisted, so a settings fix can be
     * applied and retried without leaving an uncertain media upload behind.
     *
     * @param  list<PublishGroup>  $groups
     */
    private function assertAccountsConfigured(PostsyncerConfig $config, array $groups): void
    {
        foreach ($groups as $group) {
            $this->buildAccounts(
                $config->language($group->language)['platforms'],
                $group,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $platformAccounts
     * @return list<array{id: int|string, settings: array<string, mixed>}>
     */
    private function buildAccounts(array $platformAccounts, PublishGroup $group): array
    {
        $accounts = [];

        foreach ($group->platforms as $platform) {
            $platformConfig = is_array($platformAccounts[$platform] ?? null)
                ? $platformAccounts[$platform]
                : [];
            $accountId = $platformConfig['account_id'] ?? null;

            if ($accountId === null || $accountId === '') {
                throw new PostsyncerException("No account id mapped for platform {$platform}.");
            }

            $caption = $group->captions[$platform] ?? '';
            $accounts[] = [
                'id' => $accountId,
                'settings' => $this->platformSettings($platform, $caption),
            ];
        }

        return $accounts;
    }

    /**
     * @return array<string, mixed>
     */
    private function platformSettings(string $platform, string $caption): array
    {
        if ($caption === '') {
            return match ($platform) {
                'facebook', 'instagram' => ['post_type' => 'REELS'],
                'youtube' => [
                    'video_type' => 'short',
                    'privacyStatus' => 'public',
                ],
                default => [],
            };
        }

        return match ($platform) {
            'facebook', 'instagram' => [
                'post_type' => 'REELS',
                'caption' => $caption,
            ],
            'twitter' => ['text' => $caption],
            'threads', 'bluesky' => ['title' => $caption],
            'tiktok' => ['description' => $caption],
            'youtube' => [
                'video_type' => 'short',
                'description' => $caption,
                'privacyStatus' => 'public',
            ],
            default => [],
        };
    }

    private function defaultCaption(PublishGroup $group): string
    {
        if (isset($group->captions['facebook'])) {
            return $group->captions['facebook'];
        }

        $captions = $group->captions;
        $caption = reset($captions);

        return is_string($caption) ? $caption : '';
    }

    private function assertFirstPublish(Video $video): void
    {
        if ($this->hasExistingPublicGroup($video)) {
            throw new PostsyncerException(
                'This video already has PostSyncer posts. Republish is not supported yet.'
            );
        }
    }

    private function hasExistingPublicGroup(Video $video): bool
    {
        return PublishState::hasExistingPublicGroup($video);
    }

    /**
     * Verify a created video through the canonical PostSyncer resource. The
     * create has already happened, so an incomplete or failed lookup is never
     * safe to retry automatically.
     *
     * @param  array<string, mixed>  $created
     * @param  list<int|string>  $mediaIds
     * @return array<string, mixed>
     */
    private function verifyCreatedPost(
        PostsyncerClientContract $client,
        array $created,
        PostsyncerConfig $config,
        PublishGroup $group,
        array $mediaIds,
    ): array {
        $created = $this->normalizePostResponse($created);
        $postId = $created['id'] ?? null;

        if (! $this->hasNumericPostId($postId)) {
            throw new PostsyncerException(
                'PostSyncer accepted the video create but returned no verifiable post id.',
                0,
                null,
                false,
                true,
                true,
            );
        }

        $lastException = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                usleep(100000 * $attempt);
            }

            $remote = [];

            try {
                $remote = $this->normalizePostResponse($client->getPostWithAccountDetails((string) $postId));
                $this->assertReconciledPost($remote, $config, $group, $mediaIds, $postId);

                return $remote;
            } catch (PublishWaitException $exception) {
                // A throttled lookup is a wait, not an uncertain create outcome:
                // the post was created, so the SAME job must re-release (D-08).
                throw $exception;
            } catch (Throwable $exception) {
                $lastException = $exception;

                if (! $this->shouldRetryCanonicalLookup($remote, $exception)) {
                    break;
                }
            }
        }

        $message = 'PostSyncer accepted video post '.(string) $postId
            .' but its canonical payload could not be verified.';
        if ($lastException instanceof PostsyncerException && $lastException->getCode() === 429) {
            // The 429's own text says nothing was stored, which is true of the lookup only.
            $message .= " PostSyncer's rate limit rejected the lookup (429); the post itself was created.";
        } elseif ($lastException->getMessage() !== '') {
            $message .= ' '.$lastException->getMessage();
        }

        throw new PostsyncerException(
            $message.' Reconcile PostSyncer before retrying.',
            $lastException instanceof PostsyncerException ? $lastException->getCode() : 0,
            $lastException,
            false,
            true,
            true,
        );
    }

    /**
     * PostSyncer may expose a newly-created record before its canonical
     * payload is populated. Retry only transient/asynchronous lookup states;
     * a stable payload mismatch should go straight to reconciliation.
     *
     * @param  array<string, mixed>  $remote
     */
    private function shouldRetryCanonicalLookup(array $remote, Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof PostsyncerException) {
            if (! $exception->responseReceived && $exception->getPrevious() instanceof ConnectionException) {
                return true;
            }

            $code = (int) $exception->getCode();

            if (in_array($code, [404, 408, 425, 429], true) || $code >= 500) {
                return true;
            }
        }

        return in_array(
            strtoupper((string) ($remote['status'] ?? '')),
            ['IN_QUEUE', 'PENDING', 'QUEUED'],
            true,
        );
    }

    /**
     * Prefer the latest persisted progress, but never discard a local current
     * group when its checkpoint write failed. Keeping that group is safer than
     * replaying a create whose response may already have been accepted.
     *
     * @param  array<string, mixed>|null  $local
     * @param  array<string, mixed>|null  $latest
     * @return array<string, mixed>|null
     */
    /**
     * @param  array<string, mixed>  $remote
     * @param  list<int|string>  $mediaIds
     * @param  array<string, mixed>|null  $expectedPayload
     */
    private function assertReconciledPost(
        array $remote,
        PostsyncerConfig $config,
        PublishGroup $group,
        array $mediaIds,
        int|string $postsyncerPostId,
        bool $allowFailed = false,
        ?array $expectedPayload = null,
    ): void {
        if ((string) ($remote['id'] ?? '') !== (string) $postsyncerPostId) {
            throw new PostsyncerException('The supplied PostSyncer post id was not found.');
        }

        $remoteWorkspaceId = $remote['workspace_id'] ?? data_get($remote, 'workspace.id');
        if ($remoteWorkspaceId === null
            || (string) $remoteWorkspaceId !== (string) $group->workspaceId) {
            throw new PostsyncerException(
                'The supplied PostSyncer post belongs to a different workspace.'
            );
        }

        $expected = $expectedPayload ?? $this->buildPostBody($config, $group, $mediaIds);
        $expectedContent = $expected['content'] ?? null;
        if (! is_array($expectedContent)) {
            throw new PostsyncerException(
                'The supplied PostSyncer payload snapshot has no content to verify.'
            );
        }
        $remoteContent = $remote['content'] ?? null;

        if (! is_array($remoteContent) || count($remoteContent) !== count($expectedContent)) {
            throw new PostsyncerException(
                'The supplied PostSyncer post does not match the current video publish group.'
            );
        }

        foreach ($expectedContent as $index => $expectedItem) {
            if (! is_array($expectedItem)) {
                throw new PostsyncerException(
                    'The supplied PostSyncer payload snapshot has invalid content details.'
                );
            }

            $remoteItem = $remoteContent[$index] ?? null;
            $expectedMedia = is_array($expectedItem['media'] ?? null)
                ? $expectedItem['media']
                : [];

            if (! is_array($remoteItem)) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post does not match the current video publish group.'
                );
            }

            $remoteMedia = $remoteItem['media'] ?? [];
            if (($remoteItem['text'] ?? null) !== ($expectedItem['text'] ?? null)
                || ! is_array($remoteMedia)
                || count($remoteMedia) !== count($expectedMedia)
                || $this->responseMediaIds($remoteMedia)
                    !== array_map('strval', $expectedMedia)) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post does not match the current video publish group.'
                );
            }

            $expectedCover = $expectedItem['cover_image'] ?? null;
            $remoteCover = $remoteItem['cover_image'] ?? null;
            $remoteThumbnail = is_array($remoteCover)
                ? ($remoteCover['thumbnail'] ?? null)
                : null;
            $remoteThumbnailId = is_array($remoteThumbnail)
                ? ($remoteThumbnail['id'] ?? null)
                : $remoteThumbnail;
            $expectedThumbnail = is_array($expectedCover)
                ? ($expectedCover['thumbnail'] ?? null)
                : null;
            $expectedThumbnailId = is_array($expectedThumbnail)
                ? ($expectedThumbnail['id'] ?? null)
                : $expectedThumbnail;

            if (($expectedCover === null) !== ($remoteCover === null)
                || ($expectedCover !== null
                    && (! is_array($remoteCover)
                        || (string) $remoteThumbnailId !== (string) $expectedThumbnailId))) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post does not match the current video publish group.'
                );
            }
        }

        $remotePlatforms = $remote['platforms'] ?? null;
        if (! is_array($remotePlatforms)) {
            throw new PostsyncerException(
                'The supplied PostSyncer post has no platform details to verify.'
            );
        }

        $actualPlatforms = [];
        foreach ($remotePlatforms as $platform) {
            if (is_array($platform) && is_string($platform['platform'] ?? null)) {
                $actualPlatforms[] = strtolower($platform['platform']);
            }
        }

        $expectedPlatforms = array_map('strtolower', $group->platforms);
        if (count($actualPlatforms) !== count($remotePlatforms)) {
            throw new PostsyncerException(
                'The supplied PostSyncer post does not match the current video publish group.'
            );
        }
        sort($actualPlatforms);
        sort($expectedPlatforms);

        if ($actualPlatforms !== $expectedPlatforms) {
            throw new PostsyncerException(
                'The supplied PostSyncer post does not match the current video publish group.'
            );
        }

        $expectedAccounts = $expectedPayload !== null
            ? ($expectedPayload['accounts'] ?? null)
            : $this->buildAccounts(
                $config->language($group->language)['platforms'],
                $group,
            );

        if (! is_array($expectedAccounts) || count($expectedAccounts) !== count($group->platforms)) {
            throw new PostsyncerException(
                'The supplied PostSyncer post does not contain verifiable account details.'
            );
        }

        foreach ($group->platforms as $index => $platform) {
            $remotePlatform = null;
            foreach ($remotePlatforms as $candidate) {
                if (is_array($candidate)
                    && strtolower((string) ($candidate['platform'] ?? '')) === strtolower($platform)) {
                    $remotePlatform = $candidate;

                    break;
                }
            }

            if (! is_array($remotePlatform)) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post does not match the current video publish group.'
                );
            }

            $expectedIndex = array_search($platform, $group->platforms, true);
            $expectedAccount = is_int($expectedIndex)
                ? ($expectedAccounts[$expectedIndex] ?? null)
                : null;
            $expectedAccountId = is_array($expectedAccount)
                ? ($expectedAccount['id'] ?? null)
                : null;
            $remoteAccountId = $remotePlatform['account_id'] ?? data_get($remotePlatform, 'account.id');
            if (! $this->hasExistingPostId($remoteAccountId)
                || (string) $remoteAccountId !== (string) $expectedAccountId) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post targets a different account.'
                );
            }

            $expectedSettings = is_array($expectedAccount)
                ? ($expectedAccount['settings'] ?? [])
                : [];
            $remoteSettings = $remotePlatform['settings'] ?? null;
            if ($expectedSettings !== []) {
                if (! is_array($remoteSettings)) {
                    throw new PostsyncerException(
                        'The supplied PostSyncer post has no platform settings to verify.'
                    );
                }

                foreach ($expectedSettings as $setting => $value) {
                    // PostSyncer stores Facebook and Instagram captions in
                    // content[0].text and may omit the redundant platform
                    // setting from the canonical resource. The content
                    // comparison above still verifies the exact caption.
                    if (! array_key_exists($setting, $remoteSettings)) {
                        if ($setting === 'caption'
                            && in_array(strtolower($platform), ['facebook', 'instagram'], true)) {
                            continue;
                        }

                        throw new PostsyncerException(
                            'The supplied PostSyncer post does not match the current platform settings.'
                        );
                    }

                    if ($remoteSettings[$setting] !== $value) {
                        throw new PostsyncerException(
                            'The supplied PostSyncer post does not match the current platform settings.'
                        );
                    }
                }
            }
        }

        $remoteStatus = strtoupper((string) ($remote['status'] ?? ''));
        if (! ($allowFailed && $remoteStatus === 'FAILED')) {
            $this->assertPublishableStatus(
                $remote['status'] ?? null,
                $group,
                'The supplied PostSyncer post',
            );
        }

        if (! $group->publishNow) {
            $scheduledAt = $remote['scheduled_at'] ?? null;

            if (! is_string($scheduledAt) || trim($scheduledAt) === '' || $group->when === null) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post has no verifiable schedule.'
                );
            }

            try {
                $remoteWhen = CarbonImmutable::parse($scheduledAt, $group->when->timezone);
            } catch (Throwable) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post has an invalid schedule.'
                );
            }

            if ($remoteWhen->format('Y-m-d H:i') !== $group->when->format('Y-m-d H:i')) {
                throw new PostsyncerException(
                    'The supplied PostSyncer post does not match the requested schedule.'
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function normalizePostResponse(array $response): array
    {
        return ! array_key_exists('id', $response) && is_array($response['data'] ?? null)
            ? $response['data']
            : $response;
    }

    /**
     * Rebuild only the metadata needed to validate a stored payload snapshot.
     * The current planner is intentionally not used for this group because
     * this command exists to recover from a changed plan.
     *
     * @param  array<string, mixed>  $completed
     * @param  array<string, mixed>  $expectedPayload
     */
    private function publishGroupFromSnapshot(
        array $completed,
        array $expectedPayload,
    ): PublishGroup {
        $workspaceId = $expectedPayload['workspace_id'] ?? null;
        $platforms = $completed['platforms'] ?? null;
        $language = $completed['language'] ?? null;
        $scheduleType = $expectedPayload['schedule_type'] ?? null;

        if ((! is_int($workspaceId) && ! is_string($workspaceId))
            || (string) $workspaceId === ''
            || ! is_string($language)
            || trim($language) === ''
            || ! is_array($platforms)
            || $platforms === []
            || ! is_string($scheduleType)) {
            throw new PostsyncerException(
                'The stored PostSyncer payload is not sufficient for plan-drift recovery.'
            );
        }

        $publishNow = $scheduleType === 'publish_now';
        if (! $publishNow && $scheduleType !== 'schedule') {
            throw new PostsyncerException(
                'The stored PostSyncer payload has an invalid schedule type.'
            );
        }

        $when = null;
        if (! $publishNow) {
            $scheduleFor = $expectedPayload['schedule_for'] ?? null;
            $date = is_array($scheduleFor) ? ($scheduleFor['date'] ?? null) : null;
            $time = is_array($scheduleFor) ? ($scheduleFor['time'] ?? null) : null;
            $timezone = is_array($scheduleFor) ? ($scheduleFor['timezone'] ?? null) : null;

            if (! is_string($date) || ! is_string($time) || ! is_string($timezone)
                || trim($date) === '' || trim($time) === '' || trim($timezone) === '') {
                throw new PostsyncerException(
                    'The stored PostSyncer payload has no verifiable schedule.'
                );
            }

            try {
                $when = CarbonImmutable::parse($date.' '.$time, $timezone);
            } catch (Throwable) {
                throw new PostsyncerException(
                    'The stored PostSyncer payload has an invalid schedule.'
                );
            }
        }

        return new PublishGroup(
            language: $language,
            workspaceId: $workspaceId,
            platforms: array_values(array_map('strval', $platforms)),
            mediaUrls: [],
            captions: [],
            when: $when,
            publishNow: $publishNow,
        );
    }

    /**
     * @return list<string>
     */
    private function responseMediaIds(mixed $media): array
    {
        if (! is_array($media)) {
            return [];
        }

        $ids = [];
        foreach ($media as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : $item;
            if ($this->hasExistingPostId($id)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<int|string>  $mediaIds
     * @return list<string>
     */
    private function normalizeMediaIds(array $mediaIds): array
    {
        $normalized = [];

        foreach ($mediaIds as $mediaId) {
            if (! $this->hasNumericPostId($mediaId)) {
                throw new PostsyncerException('Every reconciled PostSyncer media id must be a positive integer.');
            }

            $normalized[] = (string) $mediaId;
        }

        if (count($normalized) !== count(array_unique($normalized))) {
            throw new PostsyncerException('Reconciled PostSyncer media ids must be unique.');
        }

        return $normalized;
    }

    /**
     * @param  list<PublishGroup>  $groups
     * @param  array<string, mixed>  $options
     * @return array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}
     */
    private function planMetadata(PostsyncerConfig $config, array $groups, array $options): array
    {
        // Byte-identical hashing is owned by PlanReconciler (Pitfall 8). The
        // video's narrower option normalization is injected unchanged.
        return PlanReconciler::planMetadata(
            $config,
            $groups,
            $options,
            $this->normalizeOptions(...),
        );
    }

    /**
     * Recompute the plan from fresh subject state for the fail-closed drift
     * check. Pure plan production only — the comparison itself belongs to
     * PlanReconciler, the single final owner (T-2-08). Video has no lease step.
     *
     * @param  array<string, mixed>  $options
     * @return array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}
     */
    private function recomputePlan(Video $video, array $options): array
    {
        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);

        return $this->planMetadata(
            $config,
            $this->planner->plan($video, $config, $options),
            $options,
        );
    }

    private function startRun(Video $video, string $runToken): bool
    {
        return DB::transaction(function () use ($video, $runToken): bool {
            Workspace::query()
                ->whereKey($video->workspace_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedVideo === null) {
                return false;
            }

            $progress = $lockedVideo->publish_progress;

            // A split video handed over to SocialReins: PostSyncer's half is done.
            if ($lockedVideo->publish_state === 'succeeded'
                || (is_array($progress) && ($progress['driver'] ?? null) === SocialreinsConfig::DRIVER)) {
                return false;
            }

            if ($this->hasRunToken($progress)
                && ! $this->runTokenMatches($progress, $runToken)) {
                return false;
            }

            if (is_array($progress)) {
                $progress['run_token'] = $runToken;
            }

            $lockedVideo->forceFill([
                'publish_state' => 'running',
                'publish_error' => null,
                'publish_progress' => $progress,
            ])->save();

            return true;
        });
    }

    /**
     * @param  array<string, mixed>|null  $localProgress
     * @return bool|null True/false is whether the failure has an uncertain
     *                   outcome; null means the worker no longer owns the run.
     */
    private function recordFailureForRun(
        Video $video,
        string $runToken,
        string $originalStatus,
        ?array $localProgress,
        Throwable $exception,
    ): ?bool {
        $workspace = $video->workspace ?? new Workspace;
        $state = new PublishState(PostsyncerConfig::fromWorkspace($workspace), $workspace, $this->recorder);

        return $state->recordFailureForRun(
            $video,
            $runToken,
            $originalStatus,
            $localProgress,
            $exception,
        );
    }

    /**
     * @param  array<string, mixed>|null  $progress
     */
    private function hasRunToken(?array $progress): bool
    {
        return PublishState::hasRunToken($progress);
    }

    /**
     * @param  array<string, mixed>|null  $progress
     */
    private function runTokenMatches(?array $progress, string $runToken): bool
    {
        return PublishState::runTokenMatches($progress, $runToken);
    }

    /**
     * Correlation operation id for publish events: the persisted progress
     * operation id (written by prepareProgress) is authoritative once it
     * exists. Legacy deliveries whose progress never carried one record
     * nullable correlation columns (OBS-01 empty edge).
     *
     * @param  array<string, mixed>|null  $progress
     */
    private function eventOperationId(?array $progress): ?string
    {
        $persisted = $progress['operation_id'] ?? null;

        return is_string($persisted) && trim($persisted) !== ''
            ? $persisted
            : null;
    }

    /**
     * Retry-stage event for an attempt being handed back to the queue
     * worker's retry policy (D-04). Only the exception class short name is
     * carried — no messages, no stack traces, no config (Pitfall 4).
     */
    private function recordRetryEvent(
        Video $video,
        Throwable $exception,
        ?string $jobId,
        ?string $operationId,
        string $runToken,
        ?int $attempt,
    ): void {
        $this->recorder->record(PublishEventData::retry(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
            reason: class_basename($exception),
            attempt: $attempt,
            jobId: $jobId,
            operationId: $operationId,
            runToken: $runToken,
        ));
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     * @param  list<PublishGroup>  $groups
     * @return array<string, mixed>
     */
    private function prepareProgress(
        Video $video,
        ?array $existing,
        array $plan,
        string $runToken,
        ?string $publishError,
        PostsyncerConfig $config,
        array $groups,
    ): ?array {
        // The progress shape, stored-plan reconciliation and checkpoint RMW
        // live once in PublishState; only planner-owned hashing/legacy repair
        // remains here (staged until Plan 05 moves it to PlanReconciler).
        return (new PublishState($config, $video->workspace, $this->recorder))->prepareProgress(
            $video,
            $existing,
            $plan,
            $runToken,
            $publishError,
            $groups,
            null,
            fn (array $progress, array $plan, PostsyncerConfig $config, array $groups): array => $this->repairLegacyAccountProgress($progress, $plan, $config, $groups),
            fn (?array $storedOptions, array $planOptions): bool => is_array($storedOptions)
                && $this->canonicalJson($this->normalizeOptions($storedOptions))
                    === $this->canonicalJson($planOptions),
        );
    }

    /**
     * Move a legacy pre-create account failure onto the current plan while
     * retaining its registered media ids. Completed groups must still match
     * the new plan before normal retry validation can continue.
     *
     * @param  array<string, mixed>  $progress
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     * @param  list<PublishGroup>  $groups
     * @return array<string, mixed>
     */
    private function repairLegacyAccountProgress(
        array $progress,
        array $plan,
        PostsyncerConfig $config,
        array $groups,
    ): array {
        $current = $progress['current'] ?? null;
        $index = is_array($current) ? ($current['index'] ?? null) : null;
        $planned = is_int($index) ? ($plan['groups'][$index] ?? null) : null;
        $stored = is_int($index) ? ($progress['planned_groups'][$index] ?? null) : null;
        $group = is_int($index) ? ($groups[$index] ?? null) : null;
        $mediaUrls = is_array($current) ? ($current['media_urls'] ?? null) : null;

        if (! is_array($current)
            || ! is_int($index)
            || ! is_array($planned)
            || ! is_array($stored)
            || ($stored['group_key'] ?? null) !== ($current['group_key'] ?? null)
            || ! $group instanceof PublishGroup
            || ! is_array($mediaUrls)
            || ! array_is_list($mediaUrls)
            || count(array_filter(
                $mediaUrls,
                static fn (mixed $url): bool => is_string($url),
            )) !== count($mediaUrls)
            || MediaResolution::canonicalUrls($mediaUrls) !== MediaResolution::canonicalUrls($group->mediaUrls)
            || ! $this->legacyGroupKeyMatches($config, $group, (string) $current['group_key'])) {
            throw new PostsyncerException(
                'This video has a legacy account-mapping checkpoint that cannot be repaired safely.'
            );
        }

        $current['phase'] = 'retryable';
        $current['group_key'] = $planned['group_key'];
        $current['idempotency_key'] = $this->idempotencyKey(
            (string) $progress['operation_id'],
            $index,
            $planned['group_key'],
        );
        $progress['current'] = $current;
        $progress['plan_hash'] = $plan['hash'];
        $progress['planned_groups'] = $plan['groups'];
        $progress['state'] = 'running';

        return $progress;
    }

    /**
     * The legacy key must match the current group with only account mappings
     * changing from null to their configured values.
     */
    private function legacyGroupKeyMatches(
        PostsyncerConfig $config,
        PublishGroup $group,
        string $legacyGroupKey,
    ): bool {
        $platforms = $group->platforms;
        $variants = 1 << count($platforms);

        for ($mask = 0; $mask < $variants; $mask++) {
            $accountOverrides = [];

            foreach ($platforms as $offset => $platform) {
                if (($mask & (1 << $offset)) !== 0) {
                    $accountOverrides[$platform] = null;
                }
            }

            if ($this->groupKey($config, $group, $accountOverrides) === $legacyGroupKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function assertProgressShape(array $progress): void
    {
        PublishState::assertProgressShape('video', $progress);
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array<string, mixed>>
     */
    private function completedGroups(array $progress): array
    {
        return PublishState::completedGroups($progress);
    }

    /**
     * @param  array<string, mixed>  $progress
     * @param  list<array{index: int, group_key: string}>  $plannedGroups
     */
    private function assertCompletedGroupsBelongToPlan(array $progress, array $plannedGroups): void
    {
        PublishState::assertCompletedGroupsBelongToPlan($progress, $plannedGroups, 'video');
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>|null
     */
    private function completedGroup(array $groups, int $index, string $groupKey): ?array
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
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, mixed>  $replacement
     * @return list<array<string, mixed>>
     */
    private function upsertCompletedGroup(array $groups, array $replacement): array
    {
        $upserted = false;
        $deduplicated = [];

        foreach ($groups as $group) {
            if (($group['index'] ?? null) === ($replacement['index'] ?? null)
                && ($group['group_key'] ?? null) === ($replacement['group_key'] ?? null)) {
                if (! $upserted) {
                    $deduplicated[] = $replacement;
                    $upserted = true;
                }

                continue;
            }

            $deduplicated[] = $group;
        }

        if (! $upserted) {
            $deduplicated[] = $replacement;
        }

        return $deduplicated;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function allPlannedGroupsCompleted(array $progress): bool
    {
        return PublishState::allPlannedGroupsCompleted($progress);
    }

    /**
     * Return media ids cached after a definitive create rejection or a
     * manually reconciled media upload.
     *
     * @param  array<string, mixed>  $progress
     * @return list<int|string>|null
     */
    private function reconciledMediaIdsForGroup(
        array $progress,
        int $index,
        string $groupKey,
    ): ?array {
        $current = $progress['current'] ?? null;

        if (! is_array($current)
            || ($current['phase'] ?? null) !== 'retryable'
            || ($current['index'] ?? null) !== $index
            || ($current['group_key'] ?? null) !== $groupKey
            || ! is_array($current['media_ids'] ?? null)) {
            return null;
        }

        return array_values($current['media_ids']);
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     */
    private function hasScheduledCompletedGroup(array $groups): bool
    {
        foreach ($groups as $group) {
            if (strtoupper((string) ($group['status'] ?? '')) === 'SCHEDULED'
                || filled($group['scheduled_at'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function normalizeOptions(array $options): array
    {
        $normalized = [
            'when' => array_key_exists('when', $options) && $options['when'] !== null
                ? (string) $options['when']
                : null,
            'confirm_ask' => (bool) ($options['confirm_ask'] ?? false),
        ];

        if (array_key_exists('platforms', $options)) {
            $platforms = is_array($options['platforms'])
                ? array_values(array_map(
                    fn (mixed $platform): string => strtolower((string) $platform),
                    $options['platforms'],
                ))
                : [];
            sort($platforms);
            $normalized['platforms'] = $platforms;
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function canonicalJson(array $value): string
    {
        return PlanReconciler::canonicalJson($value);
    }

    private function idempotencyKey(string $operationId, int $index, string $groupKey): string
    {
        return hash('sha256', $operationId.'|'.$index.'|'.$groupKey);
    }

    /**
     * @param  array<string, mixed>  $accountOverrides
     */
    private function groupKey(
        PostsyncerConfig $config,
        PublishGroup $group,
        array $accountOverrides = [],
    ): string {
        return PlanReconciler::groupKey($config, $group, $accountOverrides);
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function hasRecordedPostId(Video $video, array $progress): bool
    {
        foreach ($video->postsyncer['groups'] ?? [] as $group) {
            if (is_array($group) && $this->hasExistingPostId($group['post_id'] ?? null)) {
                return true;
            }
        }

        foreach ($progress['completed_groups'] ?? [] as $group) {
            if (is_array($group) && $this->hasExistingPostId($group['post_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function hasExistingPostId(mixed $postId): bool
    {
        return PublishState::hasExistingPostId($postId);
    }

    private function hasNumericPostId(mixed $postId): bool
    {
        return PublishState::hasNumericPostId($postId);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>|null  $expectedPayload
     * @return array<string, mixed>
     */
    private function formatProgressGroup(
        PublishGroup $group,
        array $result,
        int $index,
        string $groupKey,
        bool $operatorConfirmedFailed = false,
        ?array $expectedPayload = null,
    ): array {
        $postId = $result['id'] ?? null;

        if (! $this->hasNumericPostId($postId)) {
            throw new PostsyncerException('PostSyncer returned no post id after creating a group.');
        }

        $remoteStatus = strtoupper((string) ($result['status'] ?? ''));
        $status = $operatorConfirmedFailed && $remoteStatus === 'FAILED'
            ? 'FAILED'
            : $this->assertPublishableStatus(
                $result['status'] ?? null,
                $group,
                'PostSyncer create response',
            );
        $scheduledAt = $result['scheduled_at'] ?? null;

        if (! $group->publishNow) {
            if (! is_string($scheduledAt)
                || trim($scheduledAt) === ''
                || $group->when === null) {
                throw new PostsyncerException(
                    'PostSyncer create response has no verifiable schedule.'
                );
            }

            try {
                $remoteWhen = CarbonImmutable::parse($scheduledAt, $group->when->timezone);
            } catch (Throwable) {
                throw new PostsyncerException(
                    'PostSyncer create response has an invalid schedule.'
                );
            }

            if ($remoteWhen->format('Y-m-d H:i') !== $group->when->format('Y-m-d H:i')) {
                throw new PostsyncerException(
                    'PostSyncer create response does not match the requested schedule.'
                );
            }
        }

        $formatted = [
            'index' => $index,
            'group_key' => $groupKey,
            'post_id' => (string) $postId,
            'status' => $status,
            'scheduled_at' => is_string($scheduledAt) ? $scheduledAt : null,
            'platforms' => $group->platforms,
            'language' => $group->language,
        ];

        if ($operatorConfirmedFailed) {
            $formatted['remote_status'] = $remoteStatus;
            $formatted['operator_confirmed'] = true;
        }

        if ($expectedPayload !== null) {
            $formatted['expected_payload'] = $expectedPayload;
        }

        return $formatted;
    }

    /**
     * @param  array<string, mixed>  $progressGroup
     * @return array{post_id: string, status: string, scheduled_at: string|null, platforms: list<string>, language: string}
     */
    private function publicGroup(array $progressGroup): array
    {
        $public = [
            'post_id' => (string) $progressGroup['post_id'],
            'status' => (string) $progressGroup['status'],
            'scheduled_at' => isset($progressGroup['scheduled_at'])
                ? (string) $progressGroup['scheduled_at']
                : null,
            'platforms' => is_array($progressGroup['platforms'] ?? null)
                ? array_values(array_map('strval', $progressGroup['platforms']))
                : [],
            'language' => (string) $progressGroup['language'],
        ];

        if (isset($progressGroup['remote_status'])) {
            $public['remote_status'] = (string) $progressGroup['remote_status'];
        }

        if (($progressGroup['operator_confirmed'] ?? false) === true) {
            $public['operator_confirmed'] = true;
        }

        return $public;
    }

    private function assertPublishableStatus(
        mixed $status,
        PublishGroup $group,
        string $context,
    ): string {
        if (! is_string($status) || trim($status) === '') {
            throw new PostsyncerException("{$context} has no valid lifecycle status.");
        }

        $normalized = strtoupper(trim($status));
        $acceptable = $group->publishNow
            ? ['PUBLISHED', 'IN_QUEUE', 'PENDING', 'QUEUED']
            : ['SCHEDULED', 'PUBLISHED', 'IN_QUEUE', 'PENDING', 'QUEUED'];

        if (! in_array($normalized, $acceptable, true)) {
            throw new PostsyncerException("{$context} is not in a publishable state.");
        }

        return $normalized;
    }
}
