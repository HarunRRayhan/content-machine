<?php

namespace App\Support\Postsyncer;

use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\Video;

/**
 * The SINGLE FINAL OWNER of the fail-closed plan-hash check on both publish
 * paths (T-2-08). Plan 04 staged every `$progress['plan_hash']` comparison in
 * PublishState as a behavior-preserving step; this collaborator is the one
 * final home after the relocation. No comparison remains in PublishState or
 * either Action — the Actions keep only thin public reconcile* entry points
 * that delegate here (D-13, Open Question 3).
 *
 * The canonical hash and group-key production helpers are moved verbatim from
 * PublishPostAction / PublishVideoAction: key ordering (`ksort`), the
 * `hash('sha256', ...)` call and the transient-signed-parameter stripping in
 * `stableMediaUrl` are unchanged. A byte-different hash would fail closed on
 * healthy in-flight publishes (Pitfall 8, Assumption A5), so the golden
 * plan-drift scenarios pin this output permanently.
 *
 * Concrete final class under app/Support/Postsyncer following the shape of
 * LegacyPublishProgress; it is an internal collaborator, not a contract and
 * not a container binding (D-01/D-08).
 */
final class PlanReconciler
{
    /**
     * The fail-closed snapshot check. The subject is refreshed before the
     * current plan is recomputed, so a mutation made while the job ran is
     * detected before any further progress write. The path-specific verbatim
     * message must not be substituted (Pitfall 2).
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
        if (! PublishState::runTokenMatches($subject->publish_progress, $runToken)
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

        if (! PublishState::runTokenMatches($subject->publish_progress, $runToken)) {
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
     * Reconcile the stored plan reached from prepareProgress. This is the one
     * home for every `$existing['plan_hash']` comparison; PublishState
     * delegates here instead of hosting a second copy.
     *
     * @param  array<string, mixed>  $existing
     * @param  array{hash: string, groups: list<array{index: int, group_key: string}>}  $plan
     * @return array<string, mixed>
     */
    public static function reconcileStoredPlan(array $existing, array $plan): array
    {
        $storedHash = $existing['plan_hash'] ?? null;
        $storedGroups = $existing['planned_groups'] ?? null;

        if ($storedHash === null) {
            if ($storedGroups !== []
                || PublishState::completedGroups($existing) !== []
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
            if (PublishState::completedGroups($existing) === []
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
     * Canonical JSON for hashing. Moved verbatim from the orchestrators — the
     * recursive ksort ordering is part of the persisted plan_hash contract.
     *
     * @param  array<string, mixed>  $value
     */
    public static function canonicalJson(array $value): string
    {
        return json_encode(self::canonicalValue($value), JSON_THROW_ON_ERROR);
    }

    private static function canonicalValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(
                fn (mixed $item): mixed => self::canonicalValue($item),
                $value,
            );
        }

        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[(string) $key] = self::canonicalValue($item);
        }
        ksort($canonical);

        return $canonical;
    }

    /**
     * Strip transient signing parameters so a refreshed Drive URL hashes to
     * the same group key. Moved verbatim from the orchestrators.
     */
    public static function stableMediaUrl(string $url): string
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
     * Group-key normalization, moved verbatim from both orchestrators. Only
     * the receiver changed (`self::` here instead of `$this->`); the ksort,
     * account overrides and stable media URLs are identical.
     *
     * @param  array<string, mixed>  $accountOverrides
     */
    public static function groupKey(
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

        return hash('sha256', self::canonicalJson([
            'language' => $group->language,
            'workspace_id' => (string) $group->workspaceId,
            'platforms' => $platforms,
            'accounts' => $accounts,
            'media_urls' => array_map(
                fn (string $url): string => self::stableMediaUrl($url),
                $group->mediaUrls,
            ),
            'captions' => $group->captions,
            'thread_tweets' => $group->threadTweets,
            'first_comment' => $group->firstComment,
            'when' => $group->when?->toIso8601String(),
            'publish_now' => $group->publishNow,
        ]));
    }

    /**
     * Plan-hash production, moved verbatim from both orchestrators. The
     * path-specific option normalization is injected as a callable so the
     * post's extra conditional fields stay byte-identical and the video's
     * narrower shape is preserved.
     *
     * @param  list<PublishGroup>  $groups
     * @param  array<string, mixed>  $options
     * @param  callable(array<string, mixed>): array<string, mixed>  $normalizeOptions
     * @return array{hash: string, groups: list<array{index: int, group_key: string}>, options: array<string, mixed>}
     */
    public static function planMetadata(
        PostsyncerConfig $config,
        array $groups,
        array $options,
        callable $normalizeOptions,
    ): array {
        $plannedGroups = [];

        foreach ($groups as $index => $group) {
            $plannedGroups[] = [
                'index' => $index,
                'group_key' => self::groupKey($config, $group),
            ];
        }

        $normalizedOptions = $normalizeOptions($options);
        $hash = hash('sha256', self::canonicalJson([
            'options' => $normalizedOptions,
            'groups' => $plannedGroups,
        ]));

        return [
            'hash' => $hash,
            'groups' => $plannedGroups,
            'options' => $normalizedOptions,
        ];
    }
}
