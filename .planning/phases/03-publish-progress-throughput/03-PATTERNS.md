# Phase 3: Publish Progress & Throughput - Pattern Map

**Mapped:** 2026-11-30
**Files analyzed:** 23 (4 new production, 11 modified production, 2 conditional config, 6 test/helper)
**Analogs found:** 23 / 23 (22 exact or self-extension, 1 partial)

> **Verification note:** every analog path below was read from current source this session and
> confirmed git-tracked with `git ls-files -- <path>`. The `.planning/codebase/` maps predate the
> Phase 1/2 publish-path changes; their line numbers (notably `CONCERNS.md:74-78` for
> `PostsyncerClient.php:311`) are stale and must not be used. Source is truth.
>
> **Name-collision caution:** `app/Support/Postsyncer/PublishGroup.php` already exists as a
> `final readonly class` *value object* describing one planner group (language, platforms,
> media URLs, captions). The new Eloquent model for the `publish_groups` table is
> `app/Models/PublishGroup.php` — a different class in a different namespace. Do not confuse
> them, and do not reuse the value object as the table model.

## File Classification

| New/Modified File | Role | Data Flow | Closest Analog | Match Quality |
|-------------------|------|-----------|----------------|---------------|
| `database/migrations/<new>_create_publish_groups_table.php` | migration | batch / schema | `database/migrations/2026_11_07_000001_create_socialreins_groups_table.php` | exact |
| `app/Models/PublishGroup.php` (optional) | model | CRUD | `app/Models/SocialreinsGroup.php` | exact |
| `app/Jobs/PublishPostGroupJob.php` / `PublishVideoGroupJob.php` (new, per-group child; D-16) | job | event-driven | `app/Jobs/PublishPostJob.php` | exact |
| `app/Support/Postsyncer/PublishWaitException.php` (new narrow retryable signal; Open Question 1) | utility (exception) | event-driven | `app/Support/Postsyncer/PostsyncerException.php` | exact |
| `app/Support/Postsyncer/PublishState.php` (modify) | service | CRUD (checkpoint read-modify-write) | self — sole owner being extended (D-06); row lock from `SocialreinsGroup::mutate()` | exact (self) |
| `app/Support/Postsyncer/PlanReconciler.php` (reuse / light modify) | utility | transform | self — `stableMediaUrl()` / `canonicalJson()` / `groupKey()` reused for payload hash (D-07) | exact (self) |
| `app/Support/Postsyncer/PostsyncerClient.php` (modify) | service | request-response | self — buckets + bounded polls inside existing client (D-08/D-13/D-14) | exact (self) |
| `app/Support/Socialreins/SocialreinsClient.php` (modify) | service | request-response | self — sync bucket + bounded poll fallback (D-09/D-13) | exact (self) |
| `app/Actions/Postsyncer/PublishPostAction.php` (modify) | action | request-response / CRUD | self — parent fan-out replaces serial `foreach` (D-16/D-17) | exact (self) |
| `app/Actions/Postsyncer/PublishVideoAction.php` (modify) | action | request-response / CRUD | self + `PublishPostAction.php` | exact (self) |
| `app/Jobs/PublishPostJob.php` (modify) | job | event-driven | self — re-release seam catches retryable signal (D-10) | exact (self) |
| `app/Jobs/PublishVideoJob.php` (modify) | job | event-driven | self + `PublishPostJob.php` | exact (self) |
| `app/Jobs/PublishSocialreinsJob.php` (modify) | job | event-driven | self + `PublishPostJob.php::handle()` attempt passing | exact (self) |
| `app/Actions/Postsyncer/SyncScheduledPostsAction.php` (modify/review) | action | request-response | self — sync bucket consumer via `forConfig($config, 0)` (D-12) | exact (self) |
| `app/Support/Socialreins/SocialreinsConfig.php` (review readers) | config / support | transform | self — `publish_progress` readers at lines 206-250 (D-02) | exact (self) |
| `config/queue.php` (conditional modify) | config | request-response | self — postsyncer connection budget (D-08/D-10) | exact (self) |
| `routes/console.php` (conditional modify) | config / route | batch | self — scheduler cadence for sync + reconcile | exact (self) |
| `tests/Unit/Support/Postsyncer/PublishStateTableTest.php` | test | CRUD | `tests/Unit/Support/Postsyncer/PublishStateTest.php` | exact |
| `tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php` | test | request-response | `tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php` | exact |
| `tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php` (modify) | test | request-response | self (already exists — research "Wave 0 gap" is stale) | exact (self) |
| `tests/Unit/Jobs/PublishWaitRereleaseTest.php` | test | event-driven | `tests/Unit/Jobs/PublishPostJobTest.php` | exact |
| `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` | test | CRUD + event-driven | `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` (RefreshDatabase/fixture setup; not concurrency) | partial |
| `tests/Concerns/` or `tests/Fixtures/` shared concurrency fixtures | test helper | CRUD | `tests/Fixtures/WorkspaceScopedFixture.php` + `tests/Concerns/FakesPublishChannel.php` | exact |

## Pattern Assignments

### `database/migrations/<new>_create_publish_groups_table.php` (migration, batch/schema)

**Analog:** `database/migrations/2026_11_07_000001_create_socialreins_groups_table.php`

**Imports pattern** (lines 1-7):
```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
```

**Core schema pattern** (lines 11-39) — the exact precedent for a polymorphic, sequenced,
uniquely-keyed per-group table (D-01/D-07). Column names for `publish_groups` are at planner
discretion, but keep stable slot + sequence identity, a separate payload-hash column, a state
column, `workspace_id`, and a unique composite index:
```php
Schema::create('socialreins_groups', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
    $table->string('subject_type', 10);
    $table->unsignedBigInteger('subject_id');
    $table->string('language', 20);
    // 1, 2, ... per subject and language. A new sequence is a new
    // Idempotency-Key; the same sequence always replays the first answer.
    $table->unsignedSmallInteger('sequence');
    $table->string('idempotency_key')->unique();
    $table->string('state', 20)->default('pending');
    $table->text('request');
    $table->uuid('group_id')->nullable()->unique();
    $table->unsignedInteger('expected_targets')->nullable();
    $table->unsignedSmallInteger('retry_attempt')->default(1);
    $table->json('results')->nullable();
    $table->text('error')->nullable();
    $table->timestamps();

    $table->unique(['subject_type', 'subject_id', 'language', 'sequence'], 'socialreins_groups_sequence_unique');
});
```

**Validation / invariant pattern:** the unique index is the DB-level duplicate guard; pair it
with `lockForUpdate()` in `PublishState` (see below). Add explicit lease token + run token
columns per D-20 and a `payload_hash` column separate from row identity (D-07).

**Caution:** the project rule is **additive-only migrations**. The analog's `down()` at lines
42-45 uses `Schema::dropIfExists('socialreins_groups')`; do not copy a destructive `down()` for
the new table. Reuse `PlanReconciler::stableMediaUrl()` / `canonicalJson()` for the hash instead
of writing a second normalizer.

---

### `app/Models/PublishGroup.php` (model, CRUD — optional per research)

**Analog:** `app/Models/SocialreinsGroup.php`

**Imports pattern** (lines 1-8):
```php
<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
```

**Thin model shape** (lines 30-52): fillable list, casts, workspace relation, no business logic:
```php
class SocialreinsGroup extends Model
{
    public const PENDING = 'pending';
    public const CREATED = 'created';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'workspace_id', 'subject_type', 'subject_id', 'language', 'sequence',
        'idempotency_key', 'state', 'request', 'group_id', 'expected_targets', 'retry_attempt', 'results', 'error',
    ];

    protected function casts(): array
    {
        return ['results' => 'array'];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
```

**Row-lock mutation pattern** (lines 61-86) — copy for checkpoint updates so sibling jobs
always mutate the latest row. Events must still be emitted by `PublishState` *after* the
transaction, never from a model observer (D-17):
```php
public function mutate(\Closure $change): void
{
    DB::transaction(function () use ($change): void {
        $locked = static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
        $change($locked);
        $locked->save();
    });

    $this->refresh();
}
```

**Workspace scoping:** apply the `BelongsToWorkspace` concern used across the codebase; the
`workspace_id` FK on the table plus explicit scoped queries is the tenant boundary (ASVS V4).

---

### `app/Jobs/PublishPostGroupJob.php` / `PublishVideoGroupJob.php` (job, event-driven — new, D-16/D-20)

**Analog:** `app/Jobs/PublishPostJob.php`

**Imports pattern** (lines 1-25):
```php
namespace App\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Observability\PublishEventData;
use App\Models\Post;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
```

**Queue discipline + unique/overlap pattern** (lines 23-103) — copy verbatim for child jobs:
```php
class PublishPostJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT_SECONDS = 900;
    public const LEASE_SECONDS = 1020;
    public const UNIQUE_FOR_SECONDS = self::LEASE_SECONDS;
    public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;
    public int $timeout = self::TIMEOUT_SECONDS;
    public int $tries = 3;
    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    // Fields added after jobs could be persisted: explicit defaults let old
    // serialized jobs deserialize safely (research Runtime State Inventory).
    public ?string $operationId = null;
    public ?string $leaseId = null;

    public function __construct(
        public readonly Post $post,
        public readonly array $options = [],
        public readonly ?string $runToken = null,
        ?string $operationId = null,
        ?string $leaseId = null,
    ) { ... $this->onConnection('postsyncer')->onQueue(...); }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'postsyncer:post:'.$this->post->getKey(), 60,
                self::OVERLAP_EXPIRES_AFTER_SECONDS,
            ))->shared(),
        ];
    }

    public function uniqueId(): string
    {
        return 'post:'.$this->post->getKey().':run:'.($this->runTokenOrNull() ?? 'legacy');
    }
```

Child jobs must carry their **own** lease token + run token (D-20) and key their
`WithoutOverlapping`/`uniqueId()` by subject **and slot/sequence**, not just subject id — the
parent's lock covers aggregation only.

**Handle / re-entry pattern** (lines 225-267): fresh model, `isCurrentRun()` fence, worker
`$this->job?->uuid()` and `$this->job?->attempts()` passed to the Action:
```php
public function handle(PublishPostAction $action): void
{
    $post = $this->post->fresh();
    $runToken = $this->runTokenOrNull() ?? $this->effectiveRunTokenOrNull();
    ...
    if ($post !== null && ! $this->isCurrentRun($post, $runToken)) {
        return;
    }
    ...
    $jobId = $this->job?->uuid();
    $attempt = $this->job?->attempts();
    ...
    $action->handle($this->post, $this->options, $runToken,
        $this->operationId, $this->leaseId, $jobId, $attempt);
}
```

**Same-run fence** (lines 311-322): `hash_equals($storedToken, $runToken)` on the exact string.

---

### `app/Support/Postsyncer/PublishWaitException.php` (utility/exception, event-driven — new narrow retryable signal)

**Analog:** `app/Support/Postsyncer/PostsyncerException.php`

**Imports / shape** (lines 1-22):
```php
namespace App\Support\Postsyncer;

use Exception;
use Illuminate\Http\Client\Response;
use Throwable;

class PostsyncerException extends Exception
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly bool $retryable = false,
        public readonly bool $outcomeUnknown = false,
        public readonly bool $responseReceived = false,
        public readonly bool $safeToRetry = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
```

**Error-handling pattern to copy:** a narrow exception carrying a numeric `$delaySeconds`
(or a typed retry result) that the Action throws and the job catches to call
`$this->release($delaySeconds)`. Follow the project's "optional constructor params with
defaults" rule so direct `new PublishPostAction(...)` call sites keep working. Do NOT use a
fixed Laravel `$backoff` array as the poll policy (D-10, Pitfall 8).

**Retry-After derivation** (lines 27-76 of the analog): `PostsyncerException::fromResponse()`
maps throttle 429 → `safeToRetry: true` + `retryAfter` and 408/425/429/5xx →
`outcomeUnknown: true`; reuse `retryAfter` for the release delay (D-14).

---

### `app/Support/Postsyncer/PublishState.php` (service, CRUD — SOLE checkpoint owner to extend, D-06)

**Analog:** itself (current source read in full). Shared row-lock companion from
`app/Models/SocialreinsGroup.php:77-86`.

**Imports pattern** (lines 1-16):
```php
namespace App\Support\Postsyncer;

use App\Data\Observability\PublishEventData;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\TelegramPostRequest;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
```

**Core transaction / dual-write pattern** (lines 123-177) — extend this method to write the
`publish_groups` row AND the JSON mirror in the same locked transaction (research Open
Question 2): validate the table row first, then write row + mirror, then commit:
```php
public function saveProgressForRun(
    Post|Video $subject, array $progress, string $runToken, ?string $leaseId = null,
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
            ...
            $locked->forceFill([
                'publish_progress' => $progress,
                'publish_claimed_at' => $leaseId === null ? $locked->publish_claimed_at : now(),
            ])->save();
            return true;
        }
        // Video branch writes only publish_progress (no lease columns).
        $locked = Video::query()->whereKey($subject->getKey())->lockForUpdate()->first();
        ...
        $locked->update(['publish_progress' => $progress]);
        return true;
    });
}
```

**Duplicate guard** (lines 65-91) — keep verbatim; it is the authoritative guard (D-07, Pitfall 6):
```php
public static function alreadySucceeded(Post|Video $subject): bool
{
    return $subject->publish_state === 'succeeded'
        && self::hasExistingPublicGroup($subject);
}
```

**Fail-closed validation** (lines 217-276) — extend with table-row validation but preserve the
enum sets and the exact exception message (D-05, ASVS V5):
```php
$invalid = 'PostSyncer publish progress is invalid. Reconcile the '.$subjectNoun.' before retrying.';
$state = $progress['state'] ?? null;
if (($progress['version'] ?? null) !== 1
    || ! is_string($progress['operation_id'] ?? null)
    || trim($progress['operation_id']) === ''
    || ! in_array($state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)
    || ! is_array($progress['options'] ?? null)
    || ! is_array($plannedGroups)
    || ! is_array($completedGroups)) {
    throw new PostsyncerException($invalid);
}
// 'current' phases are ['uploading', 'creating', 'retryable'] (line 269).
```

**Resume-from-checkpoint pattern** (lines 313-392, `prepareProgress()`): return `?array` where
`null` means "worker no longer owns the run"; validated existing progress is resumed, and
`PlanReconciler::reconcileStoredPlan()` remains the sole plan-hash check.

**Event emission** (lines 186-212, `recordCheckpointEvent()`): recorder called only after the
transaction returns; payload ids/counts/stages only.

**Caution:** do not add a repository/model-plus-service second writer (D-06), do not self-heal
from the JSON mirror (D-05), and remember the Post/Video lease asymmetry (Post has
`publish_claimed_at`/`publish_lease_id`, Video does not — lines 28-30).

---

### `app/Support/Postsyncer/PlanReconciler.php` (utility, transform — reuse for payload hash, D-07)

**Analog:** itself (read in full).

**Canonical helpers to reuse verbatim** (lines 160-240):
```php
public static function canonicalJson(array $value): string
{
    return json_encode(self::canonicalValue($value), JSON_THROW_ON_ERROR);
}
// canonicalValue() recursively ksort()s associative arrays (lines 165-185).

public static function stableMediaUrl(string $url): string
{
    $parts = parse_url($url);
    ...
    $transientKeys = [
        'expires', 'signature', 'x-amz-algorithm', 'x-amz-credential', 'x-amz-date',
        'x-amz-expires', 'x-amz-signedheaders', 'x-amz-signature', 'x-amz-security-token',
    ];
    ... strip transient query params, ksort($query), rebuild URL ...
    return $canonical !== '' ? $canonical : $url;
}
```

**Group-key/plan-hash production** (lines 249-325): `groupKey()` hashes canonical JSON of
language/workspace/platforms/accounts/`stableMediaUrl()` media URLs/captions/...;
`planMetadata()` produces `{hash, groups, options}`. Use these for the separate payload hash
column so a re-plan refreshing signed URLs doesn't change row identity. Golden tests pin the
byte-identical output — do not re-implement normalization.

**Fail-closed comparison** (lines 120-152, `reconcileStoredPlan()`) stays the only plan-hash
comparison; do not duplicate it in the new table code.

---

### `app/Support/Postsyncer/PostsyncerClient.php` (service, request-response — buckets + bounded polls, D-08/D-13/D-14)

**Analog:** itself (read in full); `app/Support/Socialreins/SocialreinsClient.php` for the
parallel provider-event pattern.

**Imports + constants** (lines 1-32):
```php
use App\Contracts\PostsyncerClientContract;
use App\Data\Observability\PublishEventData;
use App\Support\Observability\PublishEventRecorder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

public const PUBLISH_RATE_LIMIT_WAIT_SECONDS = 120;
private const RATE_LIMIT_BACKOFF_SECONDS = [30, 60, 60];
private const RATE_LIMIT_MAX_WAIT_SECONDS = 60;
```

**Derivation seam that separates job classes** (lines 40-68): `forConfig($config,
$rateLimitWaitSeconds, $recorder, $workspaceId)` — publish passes
`PUBLISH_RATE_LIMIT_WAIT_SECONDS`, sync passes `0`. This existing discriminator is the bucket
key (`postsyncer:publish` vs `postsyncer:sync`); D-13 forbids a new seam or named limiter.

**429 wait loop being replaced** (lines 561-598) — remove the in-client `Sleep::for($wait)->seconds()`
(D-14), keep the first-class provider event and `Retry-After` math:
```php
$wait = $exception->retryAfter === null ? $backoff[$attempt] ?? 0 : $exception->retryAfter + 2;
$wait = max(1, min($wait, self::RATE_LIMIT_MAX_WAIT_SECONDS));
if ($attempt >= $resends || $wait > $this->rateLimitWaitSeconds) { throw $exception; }
$this->rateLimitWaitSeconds -= $wait;
$this->recordProviderHttp($path, 429, $wait);
Sleep::for($wait)->seconds();   // D-14: replace with narrow retryable signal to the job
```

**Long HTTP waits to bound** (lines 337-345 and 622-628): `Http::timeout(300)` in
`downloadMedia()` and `->timeout(300)` on every `send()` request. Keep calls short; the job
re-releases with delay instead of the worker blocking.

**Provider-event pattern** (lines 740-753): `recordProviderHttp()` no-ops unless both recorder
and workspace id are set, and emits `PublishEventData::providerHttp(...)` with ids/status/path
only. Copy into the bucket path so waits are observable.

**Global-bucket constraint (research Open Question 4):** factories use `bind()` and
`forConfig()` returns fresh instances, so instance/static state is NOT global. The
contract-preserving mechanism is a private **cache-backed** counter/lock inside the client
keyed `postsyncer:publish` / `postsyncer:sync` (cache is `database` in prod, `array` in tests).
Do not silently substitute a per-process counter or add a `ProviderRateLimiter` class.

---

### `app/Support/Socialreins/SocialreinsClient.php` (service, request-response — buckets + poll fallback, D-09/D-13)

**Analog:** itself (read in full); `PostsyncerClient` for the in-client bucket/event pattern.

**Derivation + event pattern** (lines 22-45 and 246-259):
```php
public function __construct(
    private readonly SocialreinsConfig $config,
    private readonly string $language,
    private readonly ?PublishEventRecorder $recorder = null,
    private readonly ?int $workspaceId = null,
) {}

public function forLanguage(
    SocialreinsConfig $config, string $language,
    ?PublishEventRecorder $recorder = null, ?int $workspaceId = null,
): SocialreinsClientContract {
    return new self($config, $language, $recorder, $workspaceId);
}
```

**Group read for bounded fallback** (lines 63-74): `group($groupId)` calls `GET
/post-groups/{id}` and returns `{group_id, posts, expected_targets}`. Reuse it for the missed-
webhook poll; do not replace the webhook path.

**Late-snapshot protection** — merge polls via `SocialreinsResults`/`SocialreinsGroup::mutateResults()`,
never assign results directly (Pitfall 9):
```php
// app/Support/Socialreins/SocialreinsResults.php:20-24,42-47
// Merges never move a target backwards, so a late older snapshot cannot
// overwrite a newer webhook.
private const RANK = [
    'draft' => 0, 'pending' => 0, 'scheduled' => 0,
    'queued' => 1, 'publishing' => 1,
    'published' => 2, 'failed' => 2,
    'deleted' => 3,
];
```

---

### `app/Actions/Postsyncer/PublishPostAction.php` (action, request-response/CRUD — parent fan-out, D-16/D-17)

**Analog:** itself (targeted reads of lines 1-344, 340-439, 485-514, 2750-2829, 3490-3529);
`PublishVideoAction.php` mirrors it.

**Imports / constructor with concrete defaults** (lines 3-47) — must stay source-compatible:
```php
use App\Contracts\PostsyncerClientContract;
use App\Data\Observability\PublishEventData;
use App\Jobs\PublishPostJob;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PlanReconciler;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerClientFactory;
use App\Support\Postsyncer\PublishState;

public function __construct(
    private readonly PostPublishPlanner $planner,
    private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
    private readonly PostsyncerClientContract $postsyncerClient = new PostsyncerClientFactory,
) {}
```
Any new collaborator needs a concrete default (Pitfall 5).

**Serial loop being replaced** (lines 179-346): `foreach ($groups as $index => $group)` with a
`PlanReconciler::assertPlanUnchanged()` check, `idempotencyKey()`, checkpoint-before/after each
external call, and `createPost()`. The parent fan-out dispatches one child job per group instead;
children own their row/lease, parent aggregates.

**Publish client derivation** (lines 141-150):
```php
$client = $this->postsyncerClient->forConfig(
    $config,
    PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
    recorder: $this->recorder,
    workspaceId: $post->workspace_id,
);
```

**Parent-only final transition** (lines 349-393 + `finalizeSuccess()` 2753-2819): copy the
guard-heavy `DB::transaction` + `lockForUpdate()` shape; the parent is the ONLY writer of
`publish_state = 'succeeded'` (D-17/D-18). If any child failed/uncertain/capped, do not flip.

**Aggregation predicate to reuse** (lines 3495-3519): `allPlannedGroupsCompleted()` — requires
`current === null` and every planned `(index, group_key)` present in completed groups. The parent
re-checks all child rows against frozen `planned_groups` (research Open Question 5):
```php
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
            || $this->completedGroup($completedGroups, $planned['index'], $planned['group_key']) === null) {
            return false;
        }
    }
    return true;
}
```

**Catch/retry pattern** (lines 394-433 + `recordRetryEvent()` 487-505): deterministic errors
stay failed; safe transients rethrow for the worker; every retry emits `PublishEventData::retry`
with `attempt` from the worker. Extend with the new narrow wait exception so the job releases
instead of retrying blindly.

**Event-after-transaction discipline** (lines 376-393, 435-439): recorder calls only after
`DB::transaction` returns.

---

### `app/Actions/Postsyncer/PublishVideoAction.php` (action, request-response/CRUD)

**Analog:** itself (lines 1-170, 296-420) + `PublishPostAction.php` (post has leases, video
does not).

**Constructor** (lines 29-40): same concrete-default shape (`VideoPublishPlanner`,
`new PublishEventRecorder`, `new PostsyncerClientFactory`).

**Video-specific differences to preserve:** `startRun()` (lines 1662-1710) instead of
`claimPost()` — no lease columns; `assertFirstPublish($video)` without options; finalize writes
`postsyncer.groups` merged with existing groups (lines 353-359). Reuse the same aggregation
predicate `allPlannedGroupsCompleted()` (lines 1983-2015) for the parent.

**Serial loop** at lines 147-300; publish client derivation at 113-119; catch/retry at
378-433. Mirror the PostSyncer fan-out after PUB-01 is stable (ordering constraint).

---

### `app/Jobs/PublishPostJob.php` (job, event-driven — add re-release catch, D-10)

**Analog:** itself (read in full).

**Re-release seam to add** (handle at lines 225-267): wrap `$action->handle(...)` in
`try/catch (PublishWaitException $e) { $this->release($e->delaySeconds); return; }`. The worker
attempt count is already passed as `$attempt = $this->job?->attempts()` (line 250);
`release()` re-pushes the ORIGINAL payload and increments attempts (research Open Question 1),
so the authoritative wait/poll counter must live in the `publish_groups` row, and
`tries`/`retryUntil()` must be tuned so the framework doesn't kill the job before the app cap.

**Failed-job pattern** (lines 105-223): `DB::transaction` + `lockForUpdate()`, run-token and
lease checks, uncertain-outcome handling, then recorder + `report($exception)` AFTER the
transaction. Preserve verbatim; wait/release paths must not call `failed()`.

**Caution:** current `tries = 3` and `backoff = [10, 60, 300]` (lines 40-45) must not become
the poll schedule (D-10/Pitfall 8).

---

### `app/Jobs/PublishVideoJob.php` (job, event-driven)

**Analog:** itself + `PublishPostJob.php`. Same re-release catch and `$attempt` passing (lines
150-171 already pass `$attempt`); no lease columns in video's `isCurrentRun()` (lines 174-186).
`UNIQUE_FOR_SECONDS = 3600`, `tries = 3`, `backoff = [10, 60, 300]` (lines 24-37).

---

### `app/Jobs/PublishSocialreinsJob.php` (job, event-driven)

**Analog:** itself (read in full) + `PublishPostJob.php:249-266`.

Current `handle()` (lines 54-60) passes only `$this->job?->uuid()` to
`PublishToSocialreinsAction::handle()`. Add the same `$attempt = $this->job?->attempts()`
argument if the bounded-poll fallback needs the counter (research Open Question 1). `tries =
1` today (line 32); keep webhook-first and delegate any poll to
`ReconcileSocialreinsGroupsAction` with `SocialreinsResults` merge semantics.

---

### `app/Actions/Postsyncer/SyncScheduledPostsAction.php` (action, request-response — sync bucket consumer, D-12/D-15)

**Analog:** itself (read in full).

**Zero-wait derivation** (lines 82-87) is the sync bucket discriminator; leave it as `0`:
```php
$client = $clients[$record->workspace_id] ??= $this->postsyncerClient->forConfig(
    PostsyncerConfig::fromWorkspace($record->workspace),
    0,   // status sync never sleeps on 429s
);
```

**Budget constants** (lines 35-49): `MAX_REQUESTS_PER_RUN = 20`, `RATE_LIMIT_FLOOR = 30`,
`DAILY_CHECK_SHARE = 5`. The rate-limit observation (lines 114-119) stops the run when
`rateLimitRemaining() < 30`. Work is bounded to a share of the provider quota — the new bucket
must reserve the publish share so this burst cannot consume it.

**Workspace scoping** (lines 68-78): queries are `Post::query()->where('status','scheduled')`
filtered by `SocialreinsConfig::postsyncerEnabled($record->workspace)`; keep every new query
workspace-scoped.

---

### `app/Support/Socialreins/SocialreinsConfig.php` (config/support — reader review, D-02)

**Analog:** itself (targeted read lines 198-257).

**`publish_progress` readers to review** (lines 206-250):
```php
$progress = $subject->publish_progress;
return is_array($progress) && ! isset($progress['driver']) && ! self::runCreatedNothing($progress);
...
if (($subject->publish_progress['driver'] ?? null) === self::DRIVER) { return true; }
...
return is_array($subject->publish_progress);
```
These readers must keep working during dual-write; JSON stays the mirror until the follow-up
column drop. Do not switch them to the table in Phase 3 (D-02/D-04).

---

### `config/queue.php` (config — conditional, D-08/D-10)

**Analog:** itself (read lines 40-69).

```php
'postsyncer' => [
    'driver' => 'database',
    'connection' => env('DB_QUEUE_CONNECTION'),
    'table' => env('DB_QUEUE_TABLE', 'jobs'),
    'queue' => env('POSTSYNCER_QUEUE', 'postsyncer'),
    // PublishPostJob has a 900-second timeout. Leave a margin before
    // the database makes a reserved job visible again.
    'retry_after' => (int) env('POSTSYNCER_QUEUE_RETRY_AFTER', 960),
    'after_commit' => false,
],
```
Any re-release delay tuning must stay inside the 900s timeout / 960s visibility envelope.
Edit only if the poll cadence requires it.

---

### `routes/console.php` (config/route — conditional reconcile cadence)

**Analog:** itself (read lines 18-56).

```php
Schedule::command('postsyncer:sync-scheduled')->everyFiveMinutes()->withoutOverlapping(10);
...
Schedule::command('socialreins:reconcile')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('postsyncer:dispatch-pending-publishes')->everyMinute()->withoutOverlapping(2);
Schedule::command('postsyncer:watchdog')->everyMinute()->withoutOverlapping(2);
```
Follow the `->withoutOverlapping(...)` convention for any new/re-tuned reconcile command.
Uncertain-outcome paths (D-11) route to the operator command; no automatic reconcile call.

---

### `tests/Unit/Support/Postsyncer/PublishStateTableTest.php` (test, CRUD)

**Analog:** `tests/Unit/Support/Postsyncer/PublishStateTest.php`

**Imports + setup** (lines 1-41):
```php
use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

class PublishStateTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::factory()->create();
        $this->state = new PublishState(
            PostsyncerConfig::fromArray([]), $this->workspace, new PublishEventRecorder,
        );
    }
```

**Test patterns to copy:** locked-transaction checkpoint write (74-105), stale token/lease
rejection (107-132), event-survives-rollback (134-183), video lease asymmetry (185-223).
Add fail-closed assertions: missing/partial/corrupt row throws `PostsyncerException`, leaves
`publish_state` untouched, emits an event after the transaction (D-05). Use `FakesPublishChannel`
and `publishEventStages()`/`publishEventContexts()` from that concern.

---

### `tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php` (test, request-response)

**Analog:** `tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php`

**Imports + harness** (lines 1-48):
```php
use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

class PostsyncerClientInstrumentationTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;
    ...
    return new PostsyncerClient(
        PostsyncerConfig::fromWorkspace($workspace->refresh()),
        rateLimitWaitSeconds: PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
        recorder: new PublishEventRecorder,
        workspaceId: $workspace->id,
    );
```

**429-test pattern** (lines 77-95): `Sleep::fake()`, `Http::fake([... Http::sequence()->push(...,
429)->push(..., 200)])`, then assert provider_http events via `publishEventContexts()`. For
buckets, fake the clock/cache (`Cache::fake()`, `Carbon::setTestNow()`), assert a sync burst
cannot consume the publish reserve, and assert a publish 429 yields a release delay with no
`Sleep::for()` call (D-12/D-14). Payload whitelist helper at lines 57-69 protects against token
leakage (ASVS V7).

---

### `tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php` (test, request-response — modify)

**Analog:** itself (read lines 1-80) — it **exists**; add bucket tests, do not create a new file.

```php
use App\Actions\Postsyncer\SyncScheduledPostsAction;
use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncScheduledPostsActionTest extends TestCase
{
    use RefreshDatabase;

    private function configureWorkspace(Workspace $workspace): void
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'api_base' => 'https://postsyncer.com/api/v1',
        ]);
        $workspace->refresh();
    }
```
`Http::fake()` + `configureWorkspace()` setup at lines 27-76 is the pattern for a new
"sync burst does not reduce publish allowance" assertion.

---

### `tests/Unit/Jobs/PublishWaitRereleaseTest.php` (test, event-driven)

**Analog:** `tests/Unit/Jobs/PublishPostJobTest.php`

**Imports + mock pattern** (lines 1-38):
```php
use App\Actions\Postsyncer\PublishPostAction;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\PublishEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PublishPostJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_delegates_to_the_action_with_options(): void
    {
        $post = Post::factory()->create();
        $action = Mockery::mock(PublishPostAction::class);
        $action->shouldReceive('handle')->once()->with(
            Mockery::on(fn (Post $p) => $p->is($post)), $options,
            Mockery::type('string'), null, null, null, null,
        );
        (new PublishPostJob($post, $options))->handle($action);
    }
```

**Other patterns to copy:** legacy-serialized-job deserialization (lines 40-61), queue/timeout
assertions (63-95), failed-job uncertainty assertions (97-130). For the wait test, make the
mocked Action throw the narrow retryable exception and assert `release($delaySeconds)` was
called (use `InteractsWithQueue` with a fake `job` via the queue facade, or assert at the
Action/job seam). Never assert a fixed Laravel `$backoff` array as the poll schedule.

---

### `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` (test, CRUD + event-driven)

**Analog (partial):** `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` — copy its
`RefreshDatabase` + `FakesPublishChannel` + `Http::fake()` + direct-constructor fixture setup,
but it is a characterization suite, not a concurrency suite. Real-DB sibling-job concurrency
has no existing analog (see No Analog Found).

**Setup pattern** (lines 16-54):
```php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

class PublishPathGoldenTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Direct new() keeps pre-existing call sites working (D-20).
        $this->postAction = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $this->videoAction = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));
        ...
        $this->fakePublishChannel();
    }
```

**Real-DB requirement (D-19):** `RefreshDatabase` uses `.env` `DB_CONNECTION=pgsql` at the
disposable `gsd-testing-pg` (postgres:17). Assert unique constraints + `lockForUpdate()` produce
exactly one public group under concurrent sibling jobs; others must fail their lease/run-token
check. Keep the golden suite UNCHANGED.

---

### `tests/Concerns/` or `tests/Fixtures/` shared concurrency fixtures (test helper, CRUD)

**Analog:** `tests/Fixtures/WorkspaceScopedFixture.php` + `tests/Concerns/FakesPublishChannel.php`

```php
// tests/Fixtures/WorkspaceScopedFixture.php:1-20
namespace Tests\Fixtures;
use App\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class WorkspaceScopedFixture extends Model
{
    use BelongsToWorkspace;
    protected $table = 'workspace_scoped_fixtures';
    protected $fillable = ['name', 'workspace_id'];
}
```
Per the analog's comment, its table is created/dropped by the test that uses it. Put a shared
"workspace + configured PostSyncer settings + two sibling group rows" builder here, and keep
`FakesPublishChannel` for asserting event stages. Use `PostsyncerConfig::write($workspace, ...)`
as in `SyncScheduledPostsActionTest::configureWorkspace()` (lines 18-25).

## Shared Patterns

### Tenant scoping (no HTTP auth surface)
**Source:** `app/Models/SocialreinsGroup.php:48-52`, `app/Concerns/BelongsToWorkspace`,
`app/Actions/Postsyncer/SyncScheduledPostsAction.php:68-78`.
**Apply to:** every new query on `publish_groups` and every event write. Explicit
`foreignId('workspace_id')` on the table + `BelongsToWorkspace` + workspace derived from the
subject (never `CurrentWorkspace` on a worker — see `PublishEventRecorder.php:59-62`).

### Error handling
**Source:** `app/Support/Postsyncer/PublishState.php:217-276` (fail-closed),
`app/Support/Postsyncer/PostsyncerException.php:11-22` (flags),
`app/Actions/Postsyncer/PublishPostAction.php:394-439` (catch/retry/finalize).
**Apply to:** all Actions, jobs, and `PublishState` extensions. Deterministic errors stay
`failed`; uncertain outcomes stay `uncertain` with untouched `publish_state` and route to the
operator reconcile command (D-11); safe transients rethrow for the worker/re-release.

### Events and correlation (Phase 1 carried forward)
**Source:** `app/Support/Observability/PublishEventRecorder.php:41-66`,
`app/Data/Observability/PublishEventData.php:42-174` (`claim`/`checkpoint`/`retry`/`finalize`/
`providerHttp`), `app/Actions/Postsyncer/PublishPostAction.php:487-505`.
**Apply to:** every new fail-closed, cap-reached, wait, fan-out, and finalize path. One seam,
log-first, swallow DB/attach failures, **call only after the DB transaction returns**, payload
carries job id + content id + operation id + run token, never tokens/bodies.

### Locked read-modify-write / duplicate guard
**Source:** `app/Support/Postsyncer/PublishState.php:123-177`,
`app/Models/SocialreinsGroup.php:77-86`, `app/Actions/Postsyncer/PublishPostAction.php:2753-2819`.
**Apply to:** all checkpoint writes and the parent aggregation. One transaction, one
`lockForUpdate()`, validate-before-write, unique composite index on the table; no DB trigger or
model observer for final-state aggregation (D-17).

### Direct-constructor compatibility
**Source:** `app/Actions/Postsyncer/PublishPostAction.php:36-47`,
`app/Jobs/PublishPostJob.php:47-53`, `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php:38-45`.
**Apply to:** every new collaborator added to an Action or job. Give it a concrete default so
`new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver))` and old serialized jobs
keep working.

### Queue discipline
**Source:** `app/Jobs/PublishPostJob.php:27-103`, `config/queue.php:50-61`.
**Apply to:** all new jobs. `postsyncer` connection/queue, 900s timeout / 960s visibility,
`ShouldBeUnique` + `uniqueId()` + `WithoutOverlapping(...)->shared()`, explicit defaults for
late-added payload fields.

### Testing gates
**Source:** `CLAUDE.md` §5, `phpunit.xml`, `tests/TestCase.php`.
**Apply to:** every plan. Pest serial on the dedicated PostgreSQL DB; golden
`PublishPathGoldenTest` + `PublishInvariantsTest` unchanged; per-task filtered Pest +
`./vendor/bin/pint --test` + `./vendor/bin/phpstan analyse --memory-limit=1G`; every publish-path
PR waits for Harun's in-chat go before merge. No em dashes in user-facing copy.

## No Analog Found

File-level analogs exist for every entry in the classification table (23/23). These two
*aspects* have no full behavioral analog — planner should use the RESEARCH.md patterns for them:

| Aspect (within files listed above) | Role | Data Flow | Reason |
|------|------|-----------|--------|
| Real-PostgreSQL sibling-job concurrency assertions in `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` | test | CRUD + event-driven | No existing real-DB concurrency test. `PublishPathGoldenTest` supplies only the `RefreshDatabase`/`FakesPublishChannel`/`Http::fake()` setup pattern; use the D-19 skeleton from RESEARCH.md (`RefreshDatabase` + unique constraints + `lockForUpdate()`, asserting exactly one public group). The **test file's mechanics** still map exactly to `PublishPostJobTest.php` + `PublishPathGoldenTest.php`. |
| Parent fan-out + all-children-settled aggregation logic inside `PublishPostAction.php` / `PublishVideoAction.php` | action | event-driven | No existing parent→child orchestrator in the codebase; the closest is the serial `foreach` loop at `PublishPostAction.php:179-346`, which is the thing being replaced. Reuse `allPlannedGroupsCompleted()` (3495-3519) as the predicate and `finalizeSuccess()` (2753-2819) as the sole final-state writer; child-job *mechanics* map exactly to `PublishPostJob.php`. |

## Metadata

**Analog search scope:** `app/Actions/{Postsyncer,Socialreins}`, `app/Support/{Postsyncer,Socialreins,Observability}`,
`app/Jobs`, `app/Models`, `app/Contracts`, `app/Data/Observability`, `database/migrations`,
`config/queue.php`, `routes/console.php`, `tests/{Unit,Feature,Fixtures,Concerns}`.

**Files scanned:** ~120 paths (glob) plus targeted full/offset reads of 24 source and test files.

**Tracked-source gate:** all named analog paths verified with `git ls-files -- <path>` (non-empty).
No `.gsd/capabilities/` mirror paths were used.

**Pattern extraction date:** 2026-11-30
