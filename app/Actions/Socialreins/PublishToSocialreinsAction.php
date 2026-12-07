<?php

namespace App\Actions\Socialreins;

use App\Models\Post;
use App\Models\SocialreinsGroup;
use App\Models\TelegramPostRequest;
use App\Models\Video;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishGroup;
use App\Support\Postsyncer\VideoPublishPlanner;
use App\Support\Socialreins\PostGroupPayloadBuilder;
use App\Support\Socialreins\SeriesListLinks;
use App\Support\Socialreins\SocialreinsClient;
use App\Support\Socialreins\SocialreinsConfig;
use App\Support\Socialreins\SocialreinsException;
use App\Support\Socialreins\SocialreinsResults;
use App\Support\Telegram\TelegramPublishRequests;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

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
 * - A video of a series goes in the series' SocialReins list (`list_id`, `position`), which
 *   SocialReins turns into a playlist where the network has them. The list is optional: with
 *   none the video is sent without it, and a request brain refuses over its list is sent
 *   again without the list (new sequence, new key).
 */
class PublishToSocialreinsAction
{
    /** Brain's 422s of a create that are (or may be) about its `list_id` and `position`. */
    private const LIST_REFUSALS = ['invalid_set', 'invalid_position', 'invalid_post'];

    public function __construct(
        private readonly SettleSocialreinsSubjectAction $settle,
        private readonly ReconcileSocialreinsGroupsAction $reconcile,
        private readonly ResolveSocialreinsGroupAction $resolve,
        private readonly EnsureSeriesListAction $seriesList,
    ) {}

    /** @param  array{when?: string|null, platforms?: list<string>, confirm_ask?: bool, telegram_request_id?: int}  $options */
    public function handle(Post|Video $subject, array $options = []): void
    {
        try {
            $subject = $this->claim($subject, $options);
        } catch (PostsyncerException|InvalidArgumentException $exception) {
            // The approval, the Telegram request or its bot connection changed: nothing was sent.
            $this->markFailed($subject, $exception->getMessage());

            return;
        }

        if ($subject === null) {
            return;
        }

        try {
            $rows = SocialreinsResults::rowsOf($subject);
            $pending = array_values(array_filter($rows, fn (SocialreinsGroup $row): bool => $row->state === SocialreinsGroup::PENDING));

            if ($pending !== []) {
                foreach ($pending as $row) {
                    $found = $this->resolve->handle($row);

                    if ($found === ResolveSocialreinsGroupAction::MISSING) {
                        $this->send($row);
                    } elseif ($found === ResolveSocialreinsGroupAction::REJECTED && ($again = $this->withoutList($row, null)) !== null) {
                        // The lookup does not keep brain's reason: a refused request that named a list is tried once without it.
                        $this->send($again);
                    }
                }
            } else {
                $fresh = $this->createRows($subject, $rows, $options);
                $retried = $this->retryFailedGroups($rows);

                if ($fresh === [] && $retried === 0) {
                    throw new SocialreinsException($this->nothingToSend($rows));
                }

                foreach ($fresh as $row) {
                    $this->send($row);
                }
            }
        } catch (SocialreinsException|PostsyncerException|InvalidArgumentException $exception) {
            $this->markFailed($subject, $exception->getMessage());

            return;
        }

        $this->settle->handle($subject, fromJob: true);

        if (($subject->fresh()?->publish_state) === 'running') {
            $this->markFailed($subject, 'SocialReins returned no posts to track.');
        }
    }

    /** Fail a publish that is still running; a state a webhook already settled is kept. */
    public function markFailed(Post|Video $subject, string $message): void
    {
        DB::transaction(function () use ($subject, $message): void {
            $locked = $subject::query()->whereKey($subject->getKey())->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->publish_state, ['queued', 'running'], true)) {
                return;
            }

            $locked->forceFill(['publish_state' => 'failed', 'publish_error' => $message])->save();

            if ($locked instanceof Post) {
                SettleSocialreinsSubjectAction::closeTelegramRequest($locked, 'failed', $message);
            }
        });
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
     * Plan, and freeze a request for every planned language that has no live group yet. A
     * language that already has posts at SocialReins is never planned again: its failed
     * targets are retried in place.
     *
     * @param  list<SocialreinsGroup>  $rows
     * @param  array<string, mixed>  $options
     * @return list<SocialreinsGroup>
     */
    private function createRows(Post|Video $subject, array $rows, array $options): array
    {
        $workspace = $subject->workspace;
        $config = SocialreinsConfig::fromWorkspace($workspace);
        $video = $subject instanceof Video;
        $planner = $video ? app(VideoPublishPlanner::class) : app(PostPublishPlanner::class);

        /** @var list<PublishGroup> $groups */
        $groups = $planner->plan($subject, $config->planningConfig($workspace), $video ? $options : [...$options, 'motion' => true]);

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
            // A bad motion list only matters when this language's Instagram is actually sent now.
            if ($planner instanceof PostPublishPlanner && in_array('instagram', $only, true) && ($error = $planner->motionError($language)) !== null) {
                throw new PostsyncerException($error);
            }
            // A video of a series goes in the series' list; without one it publishes all the same.
            $list = $subject instanceof Video ? $this->seriesList->handle($subject, $language, $config) : null;
            $payload = $builder->build($language, $languageGroups, $video, array_values($only), $list);
            if ($payload !== null) {
                $payloads[$language] = PostGroupPayloadBuilder::encode($payload);
            }
        }

        if ($payloads === []) {
            return [];
        }

        $kind = $video ? 'video' : 'post';

        return DB::transaction(function () use ($subject, $payloads, $kind): array {
            $subject::query()->whereKey($subject->getKey())->lockForUpdate()->first();
            $created = [];

            foreach ($payloads as $language => $json) {
                $created[] = $this->freeze($subject->workspace_id, $kind, $subject->getKey(), $language, $json);
            }

            return $created;
        });
    }

    /** Store one request under the next sequence of its subject and language. Run it under the subject's row lock. */
    private function freeze(int $workspaceId, string $kind, int $subjectId, string $language, string $json): SocialreinsGroup
    {
        $sequence = 1 + (int) SocialreinsGroup::query()
            ->where('subject_type', $kind)
            ->where('subject_id', $subjectId)
            ->where('language', $language)
            ->max('sequence');

        return SocialreinsGroup::query()->create([
            'workspace_id' => $workspaceId,
            'subject_type' => $kind,
            'subject_id' => $subjectId,
            'language' => $language,
            'sequence' => $sequence,
            'idempotency_key' => "cm:ws{$workspaceId}:{$kind}:{$subjectId}:{$language}:{$sequence}",
            'state' => SocialreinsGroup::PENDING,
            'request' => $json,
        ]);
    }

    /**
     * The same request without its series list, frozen under the next sequence: for a request
     * brain refused over the list (the list is gone or of another set, or the position is not
     * taken). The list is optional, so the video goes out without it; the reason is kept on the
     * series, and the next video of the series reads the list again and makes a new one if needed.
     *
     * @return SocialreinsGroup|null null when the refusal has nothing to do with a list
     */
    private function withoutList(SocialreinsGroup $row, ?SocialreinsException $refusal): ?SocialreinsGroup
    {
        $body = json_decode($row->request, true);

        if (! is_array($body) || ! array_key_exists('list_id', $body)) {
            return null;
        }

        $aboutList = $refusal === null
            || ($refusal->status === 404 && $refusal->errorCode === 'not_found')
            || in_array($refusal->errorCode, self::LIST_REFUSALS, true);

        if (! $aboutList) {
            return null;
        }

        $subject = $row->subject();
        $series = $subject instanceof Video ? $subject->series : null;
        if ($series !== null && is_string($body['social_set_id'] ?? null)) {
            try {
                SeriesListLinks::recordProblem($series, $body['social_set_id'], 'SocialReins refused the list for '
                    .($subject->human_id ?? 'a video').', which was sent without it'
                    .($refusal === null ? '.' : ': '.$refusal->getMessage()));
            } catch (Throwable) {
                // The note is for the series page only; the video goes on without it.
            }
        }

        unset($body['list_id'], $body['position']);
        $json = PostGroupPayloadBuilder::encode($body);

        return DB::transaction(function () use ($row, $json): SocialreinsGroup {
            $class = $row->subject_type === 'video' ? Video::class : Post::class;
            $class::query()->whereKey($row->subject_id)->lockForUpdate()->first();

            return $this->freeze($row->workspace_id, $row->subject_type, $row->subject_id, $row->language, $json);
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
        $client = new SocialreinsClient(SocialreinsConfig::fromWorkspace($row->workspace), $row->language);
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

    private function send(SocialreinsGroup $row): void
    {
        $client = new SocialreinsClient(SocialreinsConfig::fromWorkspace($row->workspace), $row->language);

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

            if ($exception->isDefinitive() && ($again = $this->withoutList($row, $exception)) !== null) {
                $this->send($again);
            }

            return;
        }

        $this->resolve->markCreated($row, $body);
    }
}
