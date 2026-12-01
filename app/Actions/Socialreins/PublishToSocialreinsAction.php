<?php

namespace App\Actions\Socialreins;

use App\Contracts\SocialreinsClientContract;
use App\Data\Observability\PublishEventData;
use App\Models\Post;
use App\Models\SocialreinsGroup;
use App\Models\TelegramPostRequest;
use App\Models\Video;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishGroup;
use App\Support\Postsyncer\PublishState;
use App\Support\Postsyncer\PublishWaitException;
use App\Support\Postsyncer\VideoPublishPlanner;
use App\Support\Socialreins\PostGroupPayloadBuilder;
use App\Support\Socialreins\SocialreinsClientFactory;
use App\Support\Socialreins\SocialreinsConfig;
use App\Support\Socialreins\SocialreinsException;
use App\Support\Socialreins\SocialreinsResults;
use App\Support\Telegram\TelegramPublishRequests;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The publish job's body: plan with CM's own planners, freeze one `POST /post-groups`
 * request per language (one set and token each), and send it with a stable
 * Idempotency-Key.
 *
 * - A request that got no answer stays `pending`. The next run asks `GET /idempotency/{key}`
 *   what the key made; only when brain has nothing stored is the frozen body resent, byte
 *   for byte under the same key.
 * - A request brain refused (4xx) created nothing and was stored with its key, so the next
 *   attempt is a new sequence with a new key.
 * - A group with failed targets is never recreated: `POST /post-groups/{id}/retry` re-queues
 *   only its failed targets that are not ambiguous (each attempt has its own key). Targets
 *   brain reports as `outcome_unknown` are left for the user to check on the platform.
 * - Every create asks for `on_invalid: skip`: a platform brain left out as invalid has no post
 *   there, so the group retry cannot reach it. The next run plans it again from the subject as
 *   it is now and sends a new group (new sequence, new key) with only those platforms.
 */
class PublishToSocialreinsAction
{
    public function __construct(
        private readonly SettleSocialreinsSubjectAction $settle,
        private readonly ReconcileSocialreinsGroupsAction $reconcile,
        private readonly ResolveSocialreinsGroupAction $resolve,
        // The publish-event seam (D-06). A concrete default keeps direct
        // construction sites (jobs resolve via the container) working
        // unchanged — instrumentation must not change call sites.
        private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
        // ARCH-03 provider seam. The stateless factory default keeps container
        // and existing construction sites working; per-language clients are
        // derived through forLanguage with the exact language, recorder and
        // workspace id — no CurrentWorkspace lookup on a queue worker.
        private readonly SocialreinsClientContract $socialreinsClient = new SocialreinsClientFactory,
    ) {}

    /** @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool, telegram_request_id?: int}  $options */
    public function handle(Post|Video $subject, array $options = [], ?string $jobId = null, ?int $attempt = null): void
    {
        try {
            $subject = $this->claim($subject, $options);
        } catch (PostsyncerException|InvalidArgumentException $exception) {
            // The approval, the Telegram request or its bot connection changed: nothing was sent.
            $this->markFailed($subject, $exception->getMessage(), $jobId);

            return;
        }

        if ($subject === null) {
            return;
        }

        // D-07: claim()'s transaction has returned — the claim event is
        // recorded outside it. Observation only: behavior unchanged.
        $this->recorder->record(PublishEventData::claim(
            workspaceId: $subject->workspace_id,
            publishableType: $subject::class,
            publishableId: (int) $subject->getKey(),
            jobId: $jobId,
            operationId: $this->eventOperationId($subject->publish_progress),
        ));

        $confirmed = 0;

        try {
            $rows = SocialreinsResults::rowsOf($subject);
            $pending = array_values(array_filter($rows, fn (SocialreinsGroup $row): bool => $row->state === SocialreinsGroup::PENDING));

            if ($pending !== []) {
                foreach ($pending as $row) {
                    if ($this->resolve->handle($row) === ResolveSocialreinsGroupAction::MISSING
                        && ! $this->send($row)) {
                        // The send failed (row closed or still pending) — not
                        // a confirmed checkpoint for this run.
                        continue;
                    }

                    $confirmed++;
                    $this->recordCheckpointEvent($subject, $row, $confirmed, $jobId);
                }
            } else {
                $fresh = $this->createRows($subject, $rows, $options, $jobId);
                $retried = $this->retryFailedGroups($rows);

                if ($fresh === [] && $retried === 0) {
                    throw new SocialreinsException($this->nothingToSend($rows));
                }

                foreach ($fresh as $row) {
                    if (! $this->send($row)) {
                        continue;
                    }

                    $confirmed++;
                    $this->recordCheckpointEvent($subject, $row, $confirmed, $jobId);
                }
            }
        } catch (PublishWaitException $exception) {
            // D-09/D-14: the signed webhook stays the settlement authority. A
            // bounded fallback wait is handed back to the SAME job with one
            // correlated retry event; no results are assigned here.
            $progress = $subject->publish_progress;
            $this->recorder->record(new PublishEventData(
                workspaceId: $subject->workspace_id,
                publishableType: $subject::class,
                publishableId: (int) $subject->getKey(),
                stage: 'retry',
                jobId: $jobId,
                operationId: $this->eventOperationId($progress),
                runToken: is_array($progress) && is_string($progress['run_token'] ?? null)
                    ? $progress['run_token']
                    : null,
                payload: [
                    'reason' => class_basename($exception),
                    'attempt' => $attempt,
                    'delay_seconds' => $exception->delaySeconds,
                ],
            ));

            throw $exception;
        } catch (SocialreinsException|PostsyncerException|InvalidArgumentException $exception) {
            $this->markFailed($subject, $exception->getMessage(), $jobId);

            return;
        }

        $this->settle->handle($subject, fromJob: true);

        $state = $subject->fresh()?->publish_state;

        // Terminal outcomes are recorded after settle's transactions returned
        // (D-07). markFailed records the failed twin itself when it performs
        // the transition.
        if ($state === 'succeeded') {
            $this->recorder->record(PublishEventData::finalize(
                workspaceId: $subject->workspace_id,
                publishableType: $subject::class,
                publishableId: (int) $subject->getKey(),
                outcome: 'succeeded',
                jobId: $jobId,
                operationId: $this->eventOperationId($subject->publish_progress),
            ));

            return;
        }

        if ($state === 'running') {
            $this->markFailed($subject, 'SocialReins returned no posts to track.', $jobId);

            return;
        }

        if ($state === 'failed') {
            // The settle action settled the failure itself (every target
            // failed or is unknown) — markFailed only writes for queued/running
            // subjects, so the run's terminal outcome is recorded here.
            $this->recorder->record(PublishEventData::finalize(
                workspaceId: $subject->workspace_id,
                publishableType: $subject::class,
                publishableId: (int) $subject->getKey(),
                outcome: 'failed',
                jobId: $jobId,
                operationId: $this->eventOperationId($subject->publish_progress),
            ));
        }
    }

    /**
     * Checkpoint-stage event for one confirmed SocialReins group send (D-04).
     * Must be called only AFTER the send's row mutation committed — never
     * inside a transaction (D-07). Payload carries the language group key and
     * the run's confirmed-group count: ids and counts only (Pitfall 4).
     */
    private function recordCheckpointEvent(
        Post|Video $subject,
        SocialreinsGroup $row,
        int $completedCount,
        ?string $jobId,
    ): void {
        $this->recorder->record(PublishEventData::checkpoint(
            workspaceId: $subject->workspace_id,
            publishableType: $subject::class,
            publishableId: (int) $subject->getKey(),
            groupKey: $row->language,
            jobId: $jobId,
            provider: 'socialreins',
            payload: ['group' => $row->language, 'completed' => $completedCount],
        ));
    }

    /**
     * Fail a publish that is still running; a state a webhook already settled
     * is kept. Returns whether the transition was performed.
     */
    public function markFailed(Post|Video $subject, string $message, ?string $jobId = null): bool
    {
        $recorded = DB::transaction(function () use ($subject, $message): bool {
            $locked = $subject::query()->whereKey($subject->getKey())->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->publish_state, ['queued', 'running'], true)) {
                return false;
            }

            $locked->forceFill(['publish_state' => 'failed', 'publish_error' => $message])->save();

            if ($locked instanceof Post) {
                SettleSocialreinsSubjectAction::closeTelegramRequest($locked, 'failed', $message);
            }

            return true;
        });

        // D-07: recorded AFTER markFailed's transaction returned — never
        // inside it. Observation only: behavior unchanged.
        if ($recorded) {
            $this->recorder->record(PublishEventData::finalize(
                workspaceId: $subject->workspace_id,
                publishableType: $subject::class,
                publishableId: (int) $subject->getKey(),
                outcome: 'failed',
                jobId: $jobId,
                operationId: $this->eventOperationId($subject->publish_progress),
            ));
        }

        return $recorded;
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws PostsyncerException|InvalidArgumentException
     */
    private function claim(Post|Video $subject, array $options): Post|Video|null
    {
        return DB::transaction(function () use ($subject, $options): Post|Video|null {
            $locked = $subject::query()->whereKey($subject->getKey())->lockForUpdate()->first();

            // A queue redelivery after the first run settled must not run again.
            if ($locked === null || $locked->publish_state !== 'queued') {
                return null;
            }

            // As on the PostSyncer claim: an edit since the enqueue needs a new approval.
            if ($locked instanceof Post && ($locked->approval_state ?? 'approved') !== 'approved') {
                throw new PostsyncerException('This post needs human approval before it can be published.');
            }

            // A split post whose PostSyncer half is live must finish: the user approved the
            // post, so a request that can no longer be locked (bot disconnected or rotated) or
            // that was closed is left as it is, and the settle closes it if it still can.
            $halfLive = is_array($locked->publish_progress['split'] ?? null)
                && ($locked->postsyncer['groups'] ?? []) !== [];

            try {
                $request = $locked instanceof Post
                    ? TelegramPublishRequests::lock($locked, TelegramPublishRequests::idFrom($options))
                    : null;
            } catch (PostsyncerException|InvalidArgumentException $exception) {
                if (! $halfLive) {
                    throw $exception;
                }
                $request = null;
            }

            // As on the PostSyncer claim: a request cancelled or already published in the
            // meantime stops the run before anything is sent.
            if ($request !== null && ! $halfLive
                && in_array($request->state, [TelegramPostRequest::CANCELLED, TelegramPostRequest::PUBLISHED], true)) {
                $locked->forceFill(['publish_state' => 'idle', 'publish_error' => null])->save();

                return null;
            }

            if ($request?->state === TelegramPostRequest::FAILED) {
                $request->forceFill(['state' => TelegramPostRequest::APPROVED, 'error_message' => null])->save();
            }

            $locked->forceFill(['publish_state' => 'running'])->save();

            return $locked;
        });
    }

    /**
     * Correlation operation id for publish events: the persisted progress
     * operation id when the subject carries one (split posts planned by the
     * PostSyncer side do); legacy subjects record nullable correlation
     * columns (OBS-01 empty edge).
     *
     * @param  array<string, mixed>|null  $progress
     */
    private function eventOperationId(mixed $progress): ?string
    {
        $persisted = is_array($progress) ? ($progress['operation_id'] ?? null) : null;

        return is_string($persisted) && trim($persisted) !== ''
            ? $persisted
            : null;
    }

    /**
     * Plan, and freeze a request for every planned language that has no live group yet. A
     * language that already has posts at SocialReins is never planned again: its failed
     * targets are retried in place.
     *
     * @param  list<SocialreinsGroup>  $rows
     * @param  array<string, mixed>  $options
     * @return list<SocialreinsGroup>
     */
    private function createRows(Post|Video $subject, array $rows, array $options, ?string $jobId = null): array
    {
        $workspace = $subject->workspace;
        $config = SocialreinsConfig::fromWorkspace($workspace);
        $video = $subject instanceof Video;
        $planner = $video ? app(VideoPublishPlanner::class) : app(PostPublishPlanner::class);

        /** @var list<PublishGroup> $groups */
        $groups = $planner->plan($subject, $config->planningConfig($workspace), $options);

        [$live, $skipped] = $this->liveLanguages($rows);
        $present = [];
        foreach (array_keys(SocialreinsResults::byPlatform($rows, requireComplete: false)) as $key) {
            [$language, $name] = explode(':', $key, 2);
            $present[$language][] = $name;
        }
        $leaveOut = ! SocialreinsConfig::postsyncerEnabled($workspace);
        // Only with PostSyncer off (a move): named platforms a live language has no post for yet.
        $named = $leaveOut ? array_map(fn (mixed $platform): string => strtolower((string) $platform), (array) ($options['platforms'] ?? [])) : [];

        $byLanguage = [];
        foreach ($groups as $group) {
            $byLanguage[$group->language][] = $group;
        }

        $builder = new PostGroupPayloadBuilder($config);
        $payloads = [];
        foreach ($byLanguage as $language => $languageGroups) {
            $planned = array_values(array_unique(array_merge(...array_map(fn (PublishGroup $group): array => $group->platforms, $languageGroups))));
            // A live language only gets the platforms brain left out (and, PostSyncer off, those the
            // caller named that it has no post for yet); the rest is never sent again.
            $only = in_array($language, $live, true)
                ? array_intersect($planned, [...($skipped[$language] ?? []), ...array_diff($named, $present[$language] ?? [])])
                : $planned;
            // A platform this language's set does not cover goes nowhere: PostSyncer took it (split) or no driver can (see platformSplit()).
            $only = array_filter($only, fn (string $platform): bool => $config->covers($language, $platform, strict: $leaveOut));
            if ($only === []) {
                continue;
            }
            $payload = $builder->build($language, $languageGroups, $video, array_values($only));
            if ($payload !== null) {
                $payloads[$language] = PostGroupPayloadBuilder::encode($payload);
            }
        }

        if ($payloads === []) {
            return [];
        }

        $kind = $video ? 'video' : 'post';

        return DB::transaction(function () use ($subject, $payloads, $kind, $jobId): array {
            $subject::query()->whereKey($subject->getKey())->lockForUpdate()->first();
            $created = [];

            foreach ($payloads as $language => $json) {
                $sequence = 1 + (int) SocialreinsGroup::query()
                    ->where('subject_type', $kind)
                    ->where('subject_id', $subject->getKey())
                    ->where('language', $language)
                    ->max('sequence');

                $created[] = SocialreinsGroup::query()->create([
                    'workspace_id' => $subject->workspace_id,
                    'subject_type' => $kind,
                    'subject_id' => $subject->getKey(),
                    'language' => $language,
                    'sequence' => $sequence,
                    'idempotency_key' => "cm:ws{$subject->workspace_id}:{$kind}:{$subject->getKey()}:{$language}:{$sequence}",
                    'state' => SocialreinsGroup::PENDING,
                    'request' => $json,
                ]);

                // D-03: an in-flight checkpoint row for the SocialReins side as
                // well. socialreins_groups stays the settled-state authority;
                // this row is keyed by slot + sequence, never by the provider's
                // idempotency key. The JSON mirror is untouched for legacy
                // readers (D-02).
                $slot = array_search($language, array_keys($payloads), true);
                $slot = is_int($slot) ? $slot : 0;
                $persisted = $subject->publish_progress;
                $runToken = is_array($persisted)
                    && is_string($persisted['run_token'] ?? null)
                    && trim($persisted['run_token']) !== ''
                        ? $persisted['run_token']
                        : ($jobId ?? 'socialreins:'.$subject->getKey());

                PublishState::saveGroupCheckpoint(
                    $subject,
                    $slot,
                    $sequence,
                    'socialreins',
                    [
                        'version' => 1,
                        'operation_id' => $this->eventOperationId($subject->publish_progress),
                        'plan_hash' => hash('sha256', $json),
                        'state' => 'running',
                        'planned_groups' => [],
                        'completed_groups' => [],
                        'current' => [
                            'index' => $slot,
                            'group_key' => $language,
                            'phase' => 'creating',
                            'media_urls' => [],
                        ],
                    ],
                    $runToken,
                );
            }

            return $created;
        });
    }

    /**
     * Languages with a created group that still has posts (not all taken down), and per
     * language the platforms brain left out of the newest group that named them.
     *
     * @param  list<SocialreinsGroup>  $rows
     * @return array{0: list<string>, 1: array<string, list<string>>}
     */
    private function liveLanguages(array $rows): array
    {
        $live = [];
        $skipped = [];
        foreach (SocialreinsResults::byPlatform($rows) as $key => $platform) {
            [$language, $name] = explode(':', $key, 2);
            if ($platform['skipped']) {
                $skipped[$language][] = $name;
            } elseif ($platform['state'] !== SocialreinsResults::DELETED) {
                $live[] = $language;
            }
        }

        return [array_values(array_unique($live)), $skipped];
    }

    /**
     * Retry every created group that has a failed target. Brain decides what is safe: it
     * re-queues only failed targets that are not ambiguous and lists the rest as skipped.
     *
     * @param  list<SocialreinsGroup>  $rows
     * @return int groups a retry was sent for
     */
    private function retryFailedGroups(array $rows): int
    {
        $sent = 0;

        foreach ($rows as $row) {
            if ($row->state !== SocialreinsGroup::CREATED
                || ! $this->hasRetryable(SocialreinsResults::byPlatform([$row], requireComplete: false))) {
                continue;
            }

            // A webhook names one target; the retry should act on the whole group as it is now.
            if (! $this->reconcile->reconcileGroup($row)) {
                throw new SocialreinsException(
                    "Could not ask SocialReins about the failed posts of {$row->language}. Nothing was retried; try again shortly."
                );
            }

            if (! $this->hasRetryable(SocialreinsResults::byPlatform([$row->refresh()], requireComplete: false))) {
                continue;
            }

            $this->retryGroup($row);
            $sent++;
        }

        return $sent;
    }

    /**
     * A platform brain left out has no post in the group: a new group sends it (createRows()).
     *
     * @param  array<string, array<string, mixed>>  $platforms
     */
    private function hasRetryable(array $platforms): bool
    {
        $platforms = array_filter($platforms, fn (array $platform): bool => ! $platform['skipped']);

        return array_intersect(array_column($platforms, 'state'), [SocialreinsResults::FAILED, SocialreinsResults::PARTIAL]) !== [];
    }

    private function retryGroup(SocialreinsGroup $row): void
    {
        $client = $this->socialreinsClient->forLanguage(
            SocialreinsConfig::fromWorkspace($row->workspace),
            $row->language,
            // Provider HTTP outcomes of the run's group retry become events.
            $this->recorder,
            $row->workspace_id,
        );
        // One key per attempt: the retry has no body, so a reused key would replay an old answer.
        $key = "cm:ws{$row->workspace_id}:retry:{$row->group_id}:{$row->retry_attempt}";

        try {
            $body = $client->retryGroup((string) $row->group_id, $key);
        } catch (SocialreinsException $exception) {
            // Brain stored this answer under the key, so the next attempt needs a new one.
            if ($exception->isDefinitive()) {
                $row->mutate(function (SocialreinsGroup $locked): void {
                    $locked->retry_attempt++;
                });
            }

            match ($exception->errorCode) {
                'outcome_unknown' => $this->flagUnknown($row, (array) ($exception->body['targets'] ?? [])),
                // Still going out, or nothing failed any more: the settle that follows says which.
                'publish_in_progress', 'nothing_to_retry' => null,
                default => throw $exception,
            };

            return;
        }

        $at = time();
        $unknown = array_values(array_filter(array_map(
            fn (mixed $skipped): ?string => is_array($skipped) && is_string($skipped['target_id'] ?? null) ? $skipped['target_id'] : null,
            $body['skipped_targets'],
        )));

        $row->mutate(function (SocialreinsGroup $locked) use ($body, $at, $unknown): void {
            $results = $locked->results ?? [];
            foreach ($body['posts'] as $post) {
                if (is_array($post) && is_string($post['id'] ?? null)) {
                    $results[$post['id']] = SocialreinsResults::afterRetry(
                        $results[$post['id']] ?? ['targets' => []],
                        SocialreinsResults::fromBrainPost($post, $at),
                        $at,
                        $unknown,
                    );
                }
            }
            $locked->results = $results;
            $locked->expected_targets = $body['expected_targets'];
            $locked->retry_attempt++;
        });
    }

    /** @param  array<mixed>  $targets  brain's `targets` of a 409 outcome_unknown */
    private function flagUnknown(SocialreinsGroup $row, array $targets): void
    {
        $row->mutateResults(function (array $results) use ($targets): array {
            foreach ($targets as $target) {
                if (is_array($target) && isset($results[$target['post_id'] ?? '']['targets'][$target['target_id'] ?? ''])) {
                    $results[$target['post_id']]['targets'][$target['target_id']]['unknown'] = true;
                }
            }

            return $results;
        });
    }

    /** @param  list<SocialreinsGroup>  $rows */
    private function nothingToSend(array $rows): string
    {
        $platforms = SocialreinsResults::byPlatform($rows);
        $unknown = SocialreinsResults::withState($platforms, SocialreinsResults::UNKNOWN);

        return $unknown->isNotEmpty()
            ? SettleSocialreinsSubjectAction::unknownMessage($unknown)
            : 'Nothing to send: no platform is enabled for this post, or it is already published or still publishing.';
    }

    /**
     * Send one frozen group request. Returns whether the send was confirmed
     * (the row reached `created`); a refused or unanswered send is not.
     */
    private function send(SocialreinsGroup $row): bool
    {
        $client = $this->socialreinsClient->forLanguage(
            SocialreinsConfig::fromWorkspace($row->workspace),
            $row->language,
            // Provider HTTP outcomes of the run's group send become events.
            $this->recorder,
            $row->workspace_id,
        );

        try {
            $body = $client->createGroup($row->idempotency_key, $row->request);
        } catch (SocialreinsException $exception) {
            $row->forceFill([
                // A stored 4xx created nothing and would replay forever: close the row so
                // the next attempt gets a new key. Anything else may or may not have
                // happened, so the row stays pending and is looked up, then resent unchanged.
                'state' => $exception->isDefinitive() ? SocialreinsGroup::REJECTED : SocialreinsGroup::PENDING,
                'error' => $exception->getMessage(),
            ])->save();

            // The key was used by a different body: ask what it made instead of guessing.
            if ($exception->errorCode === 'idempotency_key_reused') {
                $this->resolve->handle($row);
            }

            return false;
        }

        $this->resolve->markCreated($row, $body);

        return true;
    }
}
