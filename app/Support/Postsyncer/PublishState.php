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
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * The one shared publish-state boundary for the post and video orchestrators
 * (D-01/D-05/D-08). Concrete, path-aware and deliberately NOT a contract or a
 * container binding (D-08). It owns the duplicate-delivery guard, the
 * lease/run-token checks, the `publish_progress` read-modify-write inside a
 * single locked transaction (D-02/D-03), and direct recorder emission ONLY
 * after a transaction has returned (D-07). The fail-closed plan-hash check has
 * been relocated to PlanReconciler, the single final owner (T-2-08); this class
 * contains no plan-hash comparison.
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
    /**
     * Flagged planner assumption (PUB-02, D-08/D-11): the bounded-wait cap is
     * 12 polls at a 30-second interval (360 seconds cumulative), inside the
     * 900-second job timeout / 960-second visibility envelope. This is
     * discretion, not a research fact; both sides of the boundary are tested.
     */
    private const POLL_ATTEMPT_CAP = 12;

    public const POLL_INTERVAL_SECONDS = 30;

    /**
     * The row states a planned group can no longer leave on its own. The
     * aggregate continuation waits for every planned row to reach one of
     * these before it decides an outcome (D-17/D-18).
     */
    private const SETTLED_GROUP_STATES = ['succeeded', 'failed', 'uncertain'];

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
     * touches a lease column (D-06/Pitfall 1). With group arguments supplied,
     * the same locked transaction also validates and upserts the targeted
     * `publish_groups` row BEFORE the JSON mirror write (D-05/D-06). No
     * recorder call happens inside the transaction — emission follows after
     * it returns (D-07). Omitting the group arguments keeps in-flight legacy
     * publishes on the JSON-only path (D-04).
     *
     * @param  array<string, mixed>  $progress
     */
    public function saveProgressForRun(
        Post|Video $subject,
        array $progress,
        string $runToken,
        ?string $leaseId = null,
        ?int $slot = null,
        ?int $sequence = null,
        ?string $provider = null,
        ?string $leaseToken = null,
        bool $requireExistingRow = false,
    ): bool {
        $invalid = null;

        $result = DB::transaction(function () use (
            $subject, $progress, $runToken, $leaseId, $slot, $sequence,
            $provider, $leaseToken, $requireExistingRow, &$invalid,
        ): bool {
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
            } else {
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
            }

            if ($slot !== null && $sequence !== null && $provider !== null) {
                // Row-before-mirror: a missing/corrupt row never reaches the
                // JSON write. A replay of an identical key is an insertOrIgnore
                // no-op, so earlier rows are never overwritten.
                $invalid = self::invalidGroupRowMessage(
                    $subject, $slot, $sequence, $provider, $progress, $requireExistingRow,
                );
                if ($invalid !== null) {
                    return false;
                }

                self::insertGroupRow(
                    $subject, $slot, $sequence, $provider, $progress,
                    $runToken, $leaseToken ?? $leaseId,
                );
            }

            if ($locked instanceof Post) {
                $locked->forceFill([
                    'publish_progress' => $progress,
                    'publish_claimed_at' => $leaseId === null ? $locked->publish_claimed_at : now(),
                ])->save();
            } else {
                $locked->update(['publish_progress' => $progress]);
            }

            return true;
        });

        if ($invalid !== null) {
            // D-05/D-07: record AFTER the transaction returned, then fail closed.
            $this->recordInvalidProgressEvent($subject, $invalid, $progress, null, null, $runToken);
            throw new PostsyncerException($invalid);
        }

        return $result;
    }

    /**
     * D-07: hash the in-flight payload with the SAME canonicalizer the plan
     * uses, normalizing media URLs through PlanReconciler (never a second
     * URL normalizer). Stored in its own column so a refreshed signed URL
     * cannot change the row identity.
     *
     * @param  array<string, mixed>  $progress
     */
    public static function groupPayloadHash(array $progress): string
    {
        $current = $progress['current'] ?? null;
        $mediaUrls = [];

        if (is_array($current)) {
            foreach ((array) ($current['media_urls'] ?? []) as $url) {
                $mediaUrls[] = is_string($url) ? PlanReconciler::stableMediaUrl($url) : (string) $url;
            }
        }

        return hash('sha256', PlanReconciler::canonicalJson([
            'operation_id' => $progress['operation_id'] ?? null,
            'plan_hash' => $progress['plan_hash'] ?? null,
            'state' => $progress['state'] ?? null,
            'group_key' => is_array($current) ? ($current['group_key'] ?? null) : null,
            'phase' => is_array($current) ? ($current['phase'] ?? null) : null,
            'media_urls' => $mediaUrls,
        ]));
    }

    /**
     * Write one checkpoint row (row only — the JSON mirror stays owned by the
     * publish progress writer). Static so SocialReins can checkpoint without
     * changing any Action constructor (Pitfall 5). A duplicate composite key
     * is an idempotent no-op (D-07); a retry uses a fresh sequence and leaves
     * earlier rows untouched.
     *
     * @param  array<string, mixed>  $progress
     */
    public static function saveGroupCheckpoint(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
        array $progress,
        string $runToken,
        ?string $leaseToken = null,
    ): bool {
        return DB::transaction(function () use (
            $subject, $slot, $sequence, $provider, $progress, $runToken, $leaseToken,
        ): bool {
            self::insertGroupRow(
                $subject, $slot, $sequence, $provider, $progress, $runToken, $leaseToken,
            );

            return true;
        });
    }

    /**
     * D-16/D-20/T-3-09: the only row mutation a per-group child is allowed to
     * make. The target row is selected by workspace + subject + slot +
     * sequence + provider and BOTH tokens must match with hash_equals before
     * anything is written, so a stale or hijacked sibling can never mark
     * another group's row as settled. The subject's publish_state is never
     * touched here: only the parent finalizes (D-17).
     *
     * @param  array<string, mixed>  $groupPayload
     */
    public static function completeGroupCheckpoint(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
        string $runToken,
        ?string $leaseToken,
        array $groupPayload,
    ): bool {
        return DB::transaction(function () use (
            $subject, $slot, $sequence, $provider, $runToken, $leaseToken, $groupPayload,
        ): bool {
            $row = self::lockedGroupRow($subject, $slot, $sequence, $provider);

            if ($row === null || ! self::rowTokensMatch($row, $runToken, $leaseToken)) {
                return false;
            }

            return (bool) DB::table('publish_groups')
                ->where('id', $row->id)
                ->update([
                    'state' => 'succeeded',
                    'phase' => null,
                    'request' => json_encode($groupPayload, JSON_THROW_ON_ERROR),
                    'error' => null,
                    'updated_at' => now(),
                ]);
        });
    }

    /**
     * D-17/D-18: record a terminal failure on ONE group row. Exactly the same
     * identity + token fence as completeGroupCheckpoint, so a stale or
     * hijacked sibling can never fail another group, and a late failure can
     * never overwrite a settled success. The subject's publish_state is never
     * touched here: only the parent finalizes (D-17), and there is no
     * `partial` state to fall back to (D-18).
     */
    public static function failGroupCheckpoint(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
        string $runToken,
        ?string $leaseToken,
        string $error,
    ): bool {
        return DB::transaction(function () use (
            $subject, $slot, $sequence, $provider, $runToken, $leaseToken, $error,
        ): bool {
            $row = self::lockedGroupRow($subject, $slot, $sequence, $provider);

            if ($row === null
                || ! self::rowTokensMatch($row, $runToken, $leaseToken)
                || (string) $row->state === 'succeeded') {
                return false;
            }

            return (bool) DB::table('publish_groups')
                ->where('id', $row->id)
                ->update([
                    'state' => 'failed',
                    'phase' => null,
                    'error' => $error,
                    'updated_at' => now(),
                ]);
        });
    }

    /**
     * One group row addressed by its full identity, locked for the caller's
     * transaction (D-07/D-20).
     */
    private static function lockedGroupRow(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
    ): ?stdClass {
        return DB::table('publish_groups')
            ->where('workspace_id', (int) $subject->workspace_id)
            ->where('subject_type', $subject instanceof Post ? 'post' : 'video')
            ->where('subject_id', (int) $subject->getKey())
            ->where('slot', $slot)
            ->where('sequence', $sequence)
            ->where('provider', $provider)
            ->lockForUpdate()
            ->first();
    }

    /**
     * A row is owned by this delivery only when its run token matches and, if
     * the caller presents one, its lease token matches too. Both comparisons
     * are hash_equals (T-3-09).
     */
    private static function rowTokensMatch(
        stdClass $row,
        string $runToken,
        ?string $leaseToken,
    ): bool {
        return ($row->run_token ?? null) !== null
            && hash_equals((string) $row->run_token, $runToken)
            && ($leaseToken === null
                || (($row->lease_token ?? null) !== null
                    && hash_equals((string) $row->lease_token, $leaseToken)));
    }

    /**
     * D-10/D-14: the authoritative wait counter. release() re-pushes the ORIGINAL
     * serialized job payload, so a mutated job property would be lost; the
     * count must live on the publish_groups row. One locked transaction
     * validates the row first with the D-05 fail-closed rule (a missing or
     * corrupt counter is never reset to zero), then increments only that row's
     * poll_attempt. The subject's publish_state is never touched.
     */
    public function incrementPollAttempt(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $runToken,
        ?string $leaseToken = null,
        ?int $attempt = null,
    ): int {
        $invalid = null;
        $pollAttempt = 0;

        DB::transaction(function () use (
            $subject, $slot, $sequence, $runToken, $leaseToken, &$invalid, &$pollAttempt,
        ): void {
            $row = self::lockedWaitGroupRow($subject, $slot, $sequence);
            $invalid = self::waitRowInvalid($subject, $row, $runToken, $leaseToken);

            if ($invalid !== null) {
                return;
            }

            $pollAttempt = (int) $row->poll_attempt + 1;
            DB::table('publish_groups')
                ->where('id', $row->id)
                ->update([
                    'poll_attempt' => $pollAttempt,
                    'updated_at' => now(),
                ]);
        });

        if ($invalid !== null) {
            throw new PostsyncerException($invalid);
        }

        return $pollAttempt;
    }

    /**
     * D-11: at the poll cap the group checkpoint becomes uncertain while the
     * subject's public publish_state stays untouched. Only the row is written;
     * an outcome event is recorded by the caller AFTER this transaction returns
     * (D-07), and resolution is left to the operator reconcile command.
     */
    public function markCheckpointUncertain(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $runToken,
        ?string $leaseToken = null,
    ): bool {
        $invalid = null;
        $updated = false;

        DB::transaction(function () use (
            $subject, $slot, $sequence, $runToken, $leaseToken, &$invalid, &$updated,
        ): void {
            $row = self::lockedWaitGroupRow($subject, $slot, $sequence);
            $invalid = self::waitRowInvalid($subject, $row, $runToken, $leaseToken);

            if ($invalid !== null) {
                return;
            }

            $updated = (bool) DB::table('publish_groups')
                ->where('id', $row->id)
                ->update([
                    'state' => 'uncertain',
                    'error' => 'Poll cap reached before a provider answer. Reconcile before retrying.',
                    'updated_at' => now(),
                ]);
        });

        if ($invalid !== null) {
            throw new PostsyncerException($invalid);
        }

        return $updated;
    }

    public static function pollAttemptCap(): int
    {
        return self::POLL_ATTEMPT_CAP;
    }

    /**
     * D-10: a re-released job carries the original payload, so the row-backed
     * counter is the only durable proof that this run is mid-poll. Used to let
     * a legitimate resume through the fresh-lease and unknown-outcome fences
     * without weakening them for ordinary duplicate deliveries.
     */
    public static function hasWaitingPollRow(Post|Video $subject, string $runToken): bool
    {
        return self::groupRowsQuery($subject)
            ->where('run_token', $runToken)
            ->where('poll_attempt', '>', 0)
            ->where('state', '!=', 'uncertain')
            ->exists();
    }

    /**
     * Whether this run already owns checkpoint rows. A resumed run must be
     * validated against them; a legacy in-flight publish (D-04) has none and
     * stays on the JSON-only path.
     */
    public static function hasGroupRowsForRun(Post|Video $subject, string $runToken): bool
    {
        return self::groupRowsQuery($subject)
            ->where('provider', 'postsyncer')
            ->where('run_token', $runToken)
            ->exists();
    }

    /**
     * D-17/D-18: the readiness gate for the aggregate continuation. A planned
     * group is settled only when its LATEST workspace-scoped row for this run
     * is terminal. A missing, foreign or corrupt row is never settled, so the
     * parent can never decide an outcome while a sibling is still queued,
     * running or unrecorded. A succeeded row must still carry the planned
     * group's own index + key in its request payload.
     *
     * @param  array<array-key, mixed>  $plannedGroups
     */
    public static function allGroupRowsSettled(
        Post|Video $subject,
        string $runToken,
        array $plannedGroups,
    ): bool {
        if (trim($runToken) === '' || $plannedGroups === []) {
            return false;
        }

        $planned = [];
        foreach ($plannedGroups as $group) {
            if (! is_array($group)
                || ! is_int($group['index'] ?? null)
                || ! is_string($group['group_key'] ?? null)
                || trim($group['group_key']) === ''
                || isset($planned[$group['index']])) {
                return false;
            }

            $planned[$group['index']] = $group['group_key'];
        }

        $latest = [];
        foreach (self::groupRowsQuery($subject)
            ->where('provider', 'postsyncer')
            ->where('run_token', $runToken)
            ->orderBy('slot')
            ->orderBy('sequence')
            ->get() as $row) {
            $slot = (int) $row->slot;
            if (! isset($latest[$slot]) || (int) $row->sequence > (int) $latest[$slot]->sequence) {
                $latest[$slot] = $row;
            }
        }

        foreach ($planned as $slot => $groupKey) {
            $row = $latest[$slot] ?? null;

            if ($row === null
                || ! in_array((string) $row->state, self::SETTLED_GROUP_STATES, true)) {
                return false;
            }

            if ((string) $row->state !== 'succeeded') {
                continue;
            }

            $payload = json_decode((string) $row->request, true);
            if (! is_array($payload)
                || ($payload['index'] ?? null) !== $slot
                || ($payload['group_key'] ?? null) !== $groupKey) {
                return false;
            }
        }

        return true;
    }

    /**
     * The workspace + subject boundary every group-row read shares (D-01/D-04).
     *
     * @return Builder
     */
    private static function groupRowsQuery(Post|Video $subject)
    {
        return DB::table('publish_groups')
            ->where('workspace_id', (int) $subject->workspace_id)
            ->where('subject_type', $subject instanceof Post ? 'post' : 'video')
            ->where('subject_id', (int) $subject->getKey());
    }

    private static function lockedWaitGroupRow(Post|Video $subject, int $slot, int $sequence): ?stdClass
    {
        return DB::table('publish_groups')
            ->where('workspace_id', (int) $subject->workspace_id)
            ->where('subject_type', $subject instanceof Post ? 'post' : 'video')
            ->where('subject_id', (int) $subject->getKey())
            ->where('slot', $slot)
            ->where('sequence', $sequence)
            ->lockForUpdate()
            ->first();
    }

    private static function waitRowInvalid(
        Post|Video $subject,
        ?stdClass $row,
        string $runToken,
        ?string $leaseToken,
    ): ?string {
        $invalid = self::invalidProgressMessage($subject);

        if ($row === null
            || ($row->provider ?? null) !== 'postsyncer'
            || ! in_array($row->state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)
            || ! is_numeric($row->poll_attempt)
            || (int) $row->poll_attempt < 0
            // Row identity is slot + sequence + run token; a fresh claim may
            // mint a new subject lease, so the lease is not a row-validity gate.
            || (($row->run_token ?? null) !== null && ! hash_equals((string) $row->run_token, $runToken))) {
            return $invalid;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private static function insertGroupRow(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
        array $progress,
        string $runToken,
        ?string $leaseToken,
    ): void {
        $current = $progress['current'] ?? null;
        $now = now();

        DB::table('publish_groups')->insertOrIgnore([
            'workspace_id' => (int) $subject->workspace_id,
            'subject_type' => $subject instanceof Post ? 'post' : 'video',
            'subject_id' => (int) $subject->getKey(),
            'provider' => $provider,
            'slot' => $slot,
            'sequence' => $sequence,
            'state' => is_string($progress['state'] ?? null) ? $progress['state'] : 'queued',
            'phase' => is_array($current) && is_string($current['phase'] ?? null)
                ? $current['phase']
                : null,
            'payload_hash' => self::groupPayloadHash($progress),
            'lease_token' => $leaseToken,
            'run_token' => $runToken,
            'poll_attempt' => 0,
            'error' => null,
            'request' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Validate all planned in-flight group rows before any write. A missing,
     * partial or corrupt row fails closed: one correlated event is recorded
     * after the read-only transaction, then the verbatim exception is thrown.
     * No JSON mirror is ever read to repair a table row (D-05).
     *
     * @param  array<string, mixed>  $progress
     */
    public function assertGroupRowsForRun(
        Post|Video $subject,
        array $progress,
        ?string $jobId = null,
        ?string $operationId = null,
        ?string $runToken = null,
        bool $requirePayloadHash = true,
    ): void {
        $invalid = null;

        DB::transaction(function () use ($subject, $progress, $requirePayloadHash, &$invalid): void {
            $invalid = self::invalidGroupRowsMessage($subject, $progress, $requirePayloadHash);
        });

        if ($invalid !== null) {
            $this->recordInvalidProgressEvent($subject, $invalid, $progress, $jobId, $operationId, $runToken);
            throw new PostsyncerException($invalid);
        }
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private static function invalidGroupRowsMessage(
        Post|Video $subject,
        array $progress,
        bool $requirePayloadHash = true,
    ): ?string {
        $invalid = self::invalidProgressMessage($subject);
        $planned = $progress['planned_groups'] ?? null;

        if (! is_array($planned)) {
            return $invalid;
        }

        foreach ($planned as $group) {
            $slot = is_array($group) && is_int($group['index'] ?? null) ? $group['index'] : null;
            $sequence = $slot === null ? null : self::latestSequence($subject, $slot);

            // A retry appends a new sequence; the latest row is the one a
            // resumed run validates, not necessarily the first sequence.
            if ($sequence === null
                || self::invalidGroupRowMessage(
                    $subject, $slot, $sequence, 'postsyncer', $progress, $requirePayloadHash,
                ) !== null) {
                return $invalid;
            }
        }

        return null;
    }

    public static function latestSequence(Post|Video $subject, int $slot): ?int
    {
        $value = DB::table('publish_groups')
            ->where('workspace_id', (int) $subject->workspace_id)
            ->where('subject_type', $subject instanceof Post ? 'post' : 'video')
            ->where('subject_id', (int) $subject->getKey())
            ->where('slot', $slot)
            ->max('sequence');

        return $value === null ? null : (int) $value;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private static function invalidGroupRowMessage(
        Post|Video $subject,
        int $slot,
        int $sequence,
        string $provider,
        array $progress,
        bool $requireExisting,
    ): ?string {
        $invalid = self::invalidProgressMessage($subject);

        $row = DB::table('publish_groups')
            ->where('workspace_id', (int) $subject->workspace_id)
            ->where('subject_type', $subject instanceof Post ? 'post' : 'video')
            ->where('subject_id', (int) $subject->getKey())
            ->where('slot', $slot)
            ->where('sequence', $sequence)
            ->first();

        if ($row === null) {
            // A fresh run legitimately has no row yet; a resumed run must.
            return $requireExisting ? $invalid : null;
        }

        if (($row->provider ?? null) !== $provider
            || ! in_array($row->state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)
            || ($row->phase !== null
                && ! in_array($row->phase, ['uploading', 'creating', 'retryable'], true))) {
            return $invalid;
        }

        // Hash drift is drift detection, not a replay guard (D-07). Only a
        // resumed run treats a mismatched hash as corrupt; an identical
        // (slot, sequence) replay stays a no-op after a re-plan refreshes
        // signed media URLs.
        if ($requireExisting
            && (! is_string($row->payload_hash)
                || $row->payload_hash === ''
                || ! hash_equals(self::groupPayloadHash($progress), $row->payload_hash))) {
            return $invalid;
        }

        return null;
    }

    public static function invalidProgressMessage(Post|Video $subject): string
    {
        return 'PostSyncer publish progress is invalid. Reconcile the '
            .($subject instanceof Post ? 'post' : 'video').' before retrying.';
    }

    /**
     * One correlated fail-closed event through the single recorder seam.
     * Ids/stages/message only — never a config object, credential or body.
     *
     * @param  array<string, mixed>  $progress
     */
    private function recordInvalidProgressEvent(
        Post|Video $subject,
        string $invalid,
        array $progress,
        ?string $jobId,
        ?string $operationId,
        ?string $runToken,
    ): void {
        $this->recorder->record(new PublishEventData(
            workspaceId: (int) $subject->workspace_id,
            publishableType: $subject::class,
            publishableId: (int) $subject->getKey(),
            stage: 'invalid_progress',
            jobId: $jobId,
            operationId: $operationId
                ?? (is_string($progress['operation_id'] ?? null) ? $progress['operation_id'] : null),
            runToken: $runToken
                ?? (is_string($progress['run_token'] ?? null) ? $progress['run_token'] : null),
            payload: ['message' => $invalid],
        ));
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

        // D-05: a resumed run must prove every planned row it will touch still
        // exists and is structurally valid before any checkpoint write. The
        // row payload hash is per-group in-flight progress, not the JSON
        // mirror's snapshot, so hash equality is not required here; the
        // structural checks (row present, provider, state, phase) are.
        if (self::hasGroupRowsForRun($subject, $runToken)) {
            try {
                $this->assertGroupRowsForRun(
                    $subject,
                    $existing,
                    null,
                    is_string($existing['operation_id'] ?? null) ? $existing['operation_id'] : null,
                    $runToken,
                    requirePayloadHash: false,
                );
            } catch (PostsyncerException) {
                // The validator already recorded one correlated event. Stop the
                // run without touching publish_state; the operator reconciles.
                return null;
            }
        }

        $legacyAccountFailure = LegacyPublishProgress::isMissingAccountFailure(
            $publishError,
            $existing,
        );

        if ($legacyAccountFailure && $repairLegacy !== null) {
            $existing = $repairLegacy($existing, $plan, $this->config, $groups);
        }

        if (! $legacyAccountFailure
            && ! self::hasWaitingPollRow($subject, $runToken)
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

        // Single-owner relocation: the stored plan-hash comparison lives in
        // PlanReconciler, not here (T-2-08).
        $existing = PlanReconciler::reconcileStoredPlan($existing, $plan);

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
     * The one planned-group completion predicate shared by both orchestrators
     * and the aggregate continuation (D-17/D-18): every planned group must
     * have its exact index + key in the completed list and no group may still
     * be in flight.
     *
     * @param  array<string, mixed>  $progress
     */
    public static function allPlannedGroupsCompleted(array $progress): bool
    {
        $plannedGroups = $progress['planned_groups'] ?? null;

        if (! is_array($plannedGroups) || ($progress['current'] ?? null) !== null) {
            return false;
        }

        $completedGroups = self::completedGroups($progress);

        foreach ($plannedGroups as $planned) {
            if (! is_array($planned)
                || ! is_int($planned['index'] ?? null)
                || ! is_string($planned['group_key'] ?? null)
                || self::completedGroup(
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
