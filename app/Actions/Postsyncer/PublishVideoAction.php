<?php

namespace App\Actions\Postsyncer;

use App\Actions\Socialreins\ContinueSplitOnSocialreinsAction;
use App\Contracts\PostsyncerClientContract;
use App\Data\Observability\PublishEventData;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\LegacyPublishProgress;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerClientFactory;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishGroup;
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

        // A duplicate delivery after finalization must not create another
        // PostSyncer post.
        if ($video->publish_state === 'succeeded' && $this->hasExistingPublicGroup($video)) {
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
                    if (! $this->assertPlanUnchanged($video, $options, $plan, $runToken)) {
                        return;
                    }
                    $groupKey = $this->groupKey($config, $group);
                    $idempotencyKey = $this->idempotencyKey(
                        (string) $progress['operation_id'],
                        $index,
                        $groupKey,
                    );

                    if ($this->completedGroup($completedGroups, $index, $groupKey) !== null) {
                        continue;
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
                        if (! $this->saveProgressForRun($video, $progress, $runToken)) {
                            return;
                        }
                        // D-07: recorded after the checkpoint transaction
                        // committed — never inside it (D-04 checkpoint).
                        $this->recordCheckpointEvent(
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
                            if (! $this->saveProgressForRun($video, $progress, $runToken)) {
                                return;
                            }
                            $this->recordCheckpointEvent(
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
                        return;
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
                    if (! $this->saveProgressForRun($video, $progress, $runToken)) {
                        return;
                    }
                    $this->recordCheckpointEvent(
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
                        return;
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
                        return;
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
                    if (! $this->saveProgressForRun($video, $progress, $runToken)) {
                        return;
                    }
                    $this->recordCheckpointEvent(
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
            $finalized = DB::transaction(function () use (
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

                if ($latestPlan['hash'] !== $plan['hash']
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

        if (($progress['plan_hash'] ?? null) !== $plan['hash']
            || ($progress['planned_groups'] ?? null) !== $plan['groups']) {
            throw new PostsyncerException(
                'The stored PostSyncer plan no longer matches this video. Reconcile it before retrying.'
            );
        }

        if (! $group instanceof PublishGroup
            || ($current['group_key'] ?? null) !== $this->groupKey($config, $group)
            || (is_array($current['media_urls'] ?? null)
                && $this->canonicalMediaUrls($current['media_urls'])
                    !== $this->canonicalMediaUrls($group->mediaUrls))) {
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

        if (($progress['plan_hash'] ?? null) !== $plan['hash']
            || ($progress['planned_groups'] ?? null) !== $plan['groups']) {
            throw new PostsyncerException(
                'The stored PostSyncer plan no longer matches this video. Reconcile it before retrying.'
            );
        }

        if (! $group instanceof PublishGroup
            || ($current['group_key'] ?? null) !== $this->groupKey($config, $group)
            || $this->canonicalMediaUrls($current['media_urls'])
                !== $this->canonicalMediaUrls($group->mediaUrls)) {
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

        if ($storedHash === $currentPlan['hash'] && $storedGroups === $currentPlan['groups']) {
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
            if ($latestPlan['hash'] !== $currentPlan['hash']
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
        $groups = $video->postsyncer['groups'] ?? null;

        if (! is_array($groups)) {
            return false;
        }

        foreach ($groups as $group) {
            if (is_array($group) && $this->hasExistingPostId($group['post_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function hasDefinitiveResponse(Throwable $exception): bool
    {
        return $exception instanceof PostsyncerException
            && $exception->responseReceived
            && ! $exception->outcomeUnknown;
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
    private function failureProgress(?array $local, ?array $latest): ?array
    {
        if ($local === null) {
            return $latest;
        }

        if ($latest === null
            || ($local['operation_id'] ?? null) !== ($latest['operation_id'] ?? null)) {
            return $local;
        }

        $merged = $latest;
        $completed = $this->completedGroups($latest);
        foreach ($this->completedGroups($local) as $localGroup) {
            $index = $localGroup['index'] ?? null;
            $groupKey = $localGroup['group_key'] ?? null;

            if (is_int($index)
                && is_string($groupKey)
                && $this->completedGroup($completed, $index, $groupKey) === null) {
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
            && $this->completedGroup(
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
        $plannedGroups = [];

        foreach ($groups as $index => $group) {
            $plannedGroups[] = [
                'index' => $index,
                'group_key' => $this->groupKey($config, $group),
            ];
        }

        $normalizedOptions = $this->normalizeOptions($options);
        $hash = hash('sha256', $this->canonicalJson([
            'options' => $normalizedOptions,
            'groups' => $plannedGroups,
        ]));

        return [
            'hash' => $hash,
            'groups' => $plannedGroups,
            'options' => $normalizedOptions,
        ];
    }

    /**
     * A publish plan is a snapshot. Refuse to create another group if the
     * video or its PostSyncer settings changed while this job ran.
     *
     * @param  array<string, mixed>  $options
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}  $plan
     */
    private function assertPlanUnchanged(
        Video $video,
        array $options,
        array $plan,
        string $runToken,
    ): bool {
        $video->refresh();
        if (! $this->runTokenMatches($video->publish_progress, $runToken)) {
            return false;
        }

        $video->loadMissing('workspace');
        $config = PostsyncerConfig::fromWorkspace($video->workspace);
        $currentPlan = $this->planMetadata(
            $config,
            $this->planner->plan($video, $config, $options),
            $options,
        );

        if ($currentPlan['hash'] !== $plan['hash']
            || $currentPlan['groups'] !== $plan['groups']) {
            throw new PostsyncerException(
                'The video changed while the PostSyncer publish was running. '
                .'Retry requires a new publish plan.'
            );
        }

        $video->refresh();

        return $this->runTokenMatches($video->publish_progress, $runToken);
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
     * Persist a progress checkpoint only while this worker still owns the
     * current run. The row lock makes the token check and write indivisible
     * from a manual retry.
     *
     * @param  array<string, mixed>  $progress
     */
    private function saveProgressForRun(Video $video, array $progress, string $runToken): bool
    {
        return DB::transaction(function () use ($video, $progress, $runToken): bool {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedVideo === null
                || (! $this->runTokenMatches($lockedVideo->publish_progress, $runToken)
                    && ! ($lockedVideo->publish_progress === null
                        && $lockedVideo->publish_state === 'running'))) {
                return false;
            }

            $lockedVideo->update(['publish_progress' => $progress]);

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
        return DB::transaction(function () use (
            $video,
            $runToken,
            $originalStatus,
            $localProgress,
            $exception,
        ): ?bool {
            $lockedVideo = Video::query()
                ->whereKey($video->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedVideo === null
                || (! $this->runTokenMatches($lockedVideo->publish_progress, $runToken)
                    && ! ($lockedVideo->publish_progress === null
                        && $lockedVideo->publish_state === 'running'))) {
                return null;
            }

            if ($lockedVideo->publish_state === 'succeeded'
                && $this->hasExistingPublicGroup($lockedVideo)) {
                return null;
            }

            $latestProgress = $lockedVideo->publish_progress;
            $failedProgress = $this->failureProgress(
                $localProgress,
                is_array($latestProgress) ? $latestProgress : null,
            );

            // A definitive create rejection is safe to retry, but the media
            // registration is not. Keep its ids so the next attempt creates
            // with the already-registered media instead of uploading again.
            if ($this->hasDefinitiveResponse($exception) && is_array($failedProgress)) {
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
                $unknownOutcome = $this->hasUnknownCurrent($failedProgress)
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

            $lockedVideo->forceFill([
                'status' => $originalStatus,
                'publish_state' => 'failed',
                'publish_error' => $error,
                'publish_progress' => $failedProgress,
            ])->save();

            return $unknownOutcome;
        });
    }

    /**
     * @param  array<string, mixed>|null  $progress
     */
    private function hasRunToken(?array $progress): bool
    {
        return is_string($progress['run_token'] ?? null)
            && trim($progress['run_token']) !== '';
    }

    /**
     * @param  array<string, mixed>|null  $progress
     */
    private function runTokenMatches(?array $progress, string $runToken): bool
    {
        return $this->hasRunToken($progress)
            && hash_equals((string) $progress['run_token'], $runToken);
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
     * Checkpoint-stage event for one committed progress checkpoint (D-04).
     * Must be called only AFTER the checkpoint's DB::transaction returned —
     * never inside it (D-07). Payload carries the group key, completed
     * count, and the persisted phase: ids, counts, and statuses only.
     *
     * @param  array<string, mixed>  $progress
     */
    private function recordCheckpointEvent(
        Video $video,
        string $groupKey,
        int $completedCount,
        array $progress,
        ?string $jobId,
        ?string $operationId,
        string $runToken,
    ): void {
        $this->recorder->record(PublishEventData::checkpoint(
            workspaceId: $video->workspace_id,
            publishableType: $video::class,
            publishableId: (int) $video->getKey(),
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

            if (! $this->saveProgressForRun($video, $progress, $runToken)) {
                return null;
            }

            return $progress;
        }

        $this->assertProgressShape($existing);

        $legacyAccountFailure = LegacyPublishProgress::isMissingAccountFailure(
            $publishError,
            $existing,
        );

        if ($legacyAccountFailure) {
            $existing = $this->repairLegacyAccountProgress($existing, $plan, $config, $groups);
        }

        if (! $legacyAccountFailure
            && ($this->hasUnknownCurrent($existing)
                || ($existing['state'] ?? null) === 'uncertain')) {
            throw new PostsyncerException(
                'A PostSyncer media upload or create has an unknown outcome. Resolve it before retrying.'
            );
        }

        $storedOptions = $existing['options'] ?? null;
        if (! is_array($storedOptions)
            || $this->canonicalJson($this->normalizeOptions($storedOptions))
                !== $this->canonicalJson($plan['options'])) {
            throw new PostsyncerException(
                'The publish options changed since this operation started. '
                .'Reconcile the existing PostSyncer posts before retrying.'
            );
        }

        $storedHash = $existing['plan_hash'] ?? null;
        $storedGroups = $existing['planned_groups'] ?? null;

        if ($storedHash === null) {
            if ($storedGroups !== []
                || $this->completedGroups($existing) !== []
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
            if ($this->completedGroups($existing) === []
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

        $this->assertCompletedGroupsBelongToPlan($existing, $plan['groups']);

        $existing['run_token'] = $runToken;
        $existing['options'] = $plan['options'];
        $existing['state'] = 'running';
        if (! $this->saveProgressForRun($video, $existing, $runToken)) {
            return null;
        }

        return $existing;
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
            || $this->canonicalMediaUrls($mediaUrls) !== $this->canonicalMediaUrls($group->mediaUrls)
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
     * @param  array<mixed>  $urls
     * @return list<string>
     */
    private function canonicalMediaUrls(array $urls): array
    {
        $canonical = [];

        foreach ($urls as $url) {
            $canonical[] = $this->stableMediaUrl((string) $url);
        }

        return $canonical;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function assertProgressShape(array $progress): void
    {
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
            throw new PostsyncerException(
                'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
            );
        }

        if (array_key_exists('run_token', $progress)
            && (! is_string($progress['run_token']) || trim($progress['run_token']) === '')) {
            throw new PostsyncerException(
                'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
            );
        }

        foreach ($plannedGroups as $planned) {
            if (! is_array($planned)
                || ! is_int($planned['index'] ?? null)
                || ! is_string($planned['group_key'] ?? null)
                || trim($planned['group_key']) === '') {
                throw new PostsyncerException(
                    'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
                );
            }
        }

        foreach ($completedGroups as $completed) {
            if (! is_array($completed)
                || ! is_int($completed['index'] ?? null)
                || ! is_string($completed['group_key'] ?? null)
                || ! $this->hasExistingPostId($completed['post_id'] ?? null)
                || (array_key_exists('expected_payload', $completed)
                    && ! is_array($completed['expected_payload']))) {
                throw new PostsyncerException(
                    'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
                );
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
            throw new PostsyncerException(
                'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
            );
        }

        if (is_array($current) && ($current['phase'] ?? null) === 'uploading'
            && (! is_array($current['media_urls'] ?? null) || $current['media_urls'] === [])) {
            throw new PostsyncerException(
                'PostSyncer publish progress is invalid. Reconcile the video before retrying.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array<string, mixed>>
     */
    private function completedGroups(array $progress): array
    {
        $groups = $progress['completed_groups'] ?? [];

        return is_array($groups)
            ? array_values(array_filter($groups, static fn (mixed $group): bool => is_array($group)))
            : [];
    }

    /**
     * @param  array<string, mixed>  $progress
     * @param  list<array{index: int, group_key: string}>  $plannedGroups
     */
    private function assertCompletedGroupsBelongToPlan(array $progress, array $plannedGroups): void
    {
        $seen = [];

        foreach ($this->completedGroups($progress) as $completed) {
            $index = $completed['index'] ?? null;
            $key = $completed['group_key'] ?? null;
            $planned = is_int($index) ? ($plannedGroups[$index] ?? null) : null;

            if (! is_int($index)
                || ! is_string($key)
                || isset($seen[$index])
                || ! is_array($planned)
                || $planned['group_key'] !== $key) {
                throw new PostsyncerException(
                    'Existing PostSyncer progress does not match this video publish plan. '
                    .'Reconcile it before retrying.'
                );
            }

            $seen[$index] = true;
        }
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
        $plannedGroups = $progress['planned_groups'] ?? null;

        if (! is_array($plannedGroups) || ($progress['current'] ?? null) !== null) {
            return false;
        }

        $completedGroups = $this->completedGroups($progress);

        foreach ($plannedGroups as $planned) {
            if (! is_array($planned)
                || ! is_int($planned['index'] ?? null)
                || ! is_string($planned['group_key'] ?? null)
                || $this->completedGroup(
                    $completedGroups,
                    $planned['index'],
                    $planned['group_key'],
                ) === null) {
                return false;
            }
        }

        return true;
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
        return json_encode($this->canonicalValue($value), JSON_THROW_ON_ERROR);
    }

    private function canonicalValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(
                fn (mixed $item): mixed => $this->canonicalValue($item),
                $value,
            );
        }

        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[(string) $key] = $this->canonicalValue($item);
        }
        ksort($canonical);

        return $canonical;
    }

    /**
     * A current group means the external create may have happened without a
     * response being persisted. Replaying it would be unsafe.
     *
     * @param  array<string, mixed>  $progress
     */
    private function hasUnknownCurrent(array $progress): bool
    {
        if (! array_key_exists('current', $progress) || $progress['current'] === null) {
            return false;
        }

        return ! is_array($progress['current'])
            || ($progress['current']['phase'] ?? null) !== 'retryable';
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
        $langConfig = $config->language($group->language);
        $platformAccounts = $langConfig['platforms'];
        $accounts = [];
        $platforms = $group->platforms;
        sort($platforms);

        foreach ($platforms as $platform) {
            $platformConfig = is_array($platformAccounts[$platform] ?? null)
                ? $platformAccounts[$platform]
                : [];
            $accounts[$platform] = array_key_exists($platform, $accountOverrides)
                ? $accountOverrides[$platform]
                : ($platformConfig['account_id'] ?? null);
        }

        ksort($accounts);

        return hash('sha256', $this->canonicalJson([
            'language' => $group->language,
            'workspace_id' => (string) $group->workspaceId,
            'platforms' => $platforms,
            'accounts' => $accounts,
            'media_urls' => array_map(
                fn (string $url): string => $this->stableMediaUrl($url),
                $group->mediaUrls,
            ),
            'captions' => $group->captions,
            'thread_tweets' => $group->threadTweets,
            'first_comment' => $group->firstComment,
            'when' => $group->when?->toIso8601String(),
            'publish_now' => $group->publishNow,
        ]));
    }

    private function stableMediaUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return $url;
        }

        $query = [];
        if (is_string($parts['query'] ?? null)) {
            parse_str($parts['query'], $query);
        }

        $transientKeys = [
            'expires',
            'signature',
            'x-amz-algorithm',
            'x-amz-credential',
            'x-amz-date',
            'x-amz-expires',
            'x-amz-signedheaders',
            'x-amz-signature',
            'x-amz-security-token',
        ];

        foreach (array_keys($query) as $key) {
            if (in_array(strtolower((string) $key), $transientKeys, true)) {
                unset($query[$key]);
            }
        }

        ksort($query);

        $canonical = '';
        if (isset($parts['scheme'])) {
            $canonical .= $parts['scheme'].'://';
        }
        if (isset($parts['host'])) {
            $canonical .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $canonical .= ':'.$parts['port'];
        }
        $canonical .= $parts['path'] ?? '';
        if ($query !== []) {
            $canonical .= '?'.http_build_query($query);
        }

        return $canonical !== '' ? $canonical : $url;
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
        if (is_int($postId) || is_float($postId)) {
            return $postId > 0;
        }

        return is_string($postId) && trim($postId) !== '';
    }

    private function hasNumericPostId(mixed $postId): bool
    {
        return is_int($postId)
            ? $postId > 0
            : is_string($postId) && ctype_digit($postId) && (int) $postId > 0;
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
