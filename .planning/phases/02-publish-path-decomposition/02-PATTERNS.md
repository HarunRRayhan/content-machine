# Phase 2: Publish Path Decomposition - Pattern Map

**Mapped:** 2026-11-30
**Files analyzed:** 17 rows (7 new files, 7 core modified files, 1 grouped set of the 12 remaining client-construction call sites, 2 implied PR-3+ collaborators)
**Analogs found:** 15 / 17

> Every analog path below was verified with `git ls-files -- <path>` (non-empty = tracked). No
> `.gsd/capabilities/` mirror or gitignored runtime path appears in this document.

## File Classification

| New/Modified File | Role | Data Flow | Closest Analog | Match Quality |
|-------------------|------|-----------|----------------|---------------|
| `app/Contracts/PostsyncerClientContract.php` (NEW) | contract (interface) | request-response (provider HTTP) | `app/Contracts/PexelsProvider.php` | exact |
| `app/Contracts/SocialreinsClientContract.php` (NEW) | contract (interface) | request-response + factory | `app/Support/Telegram/TelegramClientContract.php` | role-match |
| `app/Support/Postsyncer/PublishState.php` (NEW) | service / domain collaborator | CRUD (JSON RMW in `DB::transaction`) + event-driven (recorder emission) | `app/Support/Postsyncer/LegacyPublishProgress.php` (shape) + extraction bodies from `PublishPostAction.php` / `PublishVideoAction.php` | role-match |
| `app/Providers/AppServiceProvider.php` (MODIFY) | provider / config | request-response (DI binding) | itself, lines 36-53 | exact (self) |
| `app/Actions/Postsyncer/PublishPostAction.php` (SLIM) | service / orchestrator | CRUD + request-response | itself (before-state) + `app/Actions/Pexels/SearchPexelsPhotosAction.php` (thin target) | exact (self) |
| `app/Actions/Postsyncer/PublishVideoAction.php` (SLIM) | service / orchestrator | CRUD + request-response | itself (before-state) + `app/Actions/Pexels/SearchPexelsPhotosAction.php` (thin target) | exact (self) |
| `app/Support/Postsyncer/PostsyncerClient.php` (MODIFY) | service (HTTP client) | request-response | `app/Support/Pexels/HttpPexelsProvider.php` (implements pattern) | role-match |
| `app/Support/Socialreins/SocialreinsClient.php` (MODIFY) | service (HTTP client) | request-response + factory | itself (constructor/methods) + `app/Support/Telegram/HttpTelegramClient.php` (implements pattern) | exact (self) |
| `app/Actions/Socialreins/PublishToSocialreinsAction.php` (MODIFY) | service | request-response | itself, lines 454-460 | exact (self) |
| `app/Actions/Postsyncer/SyncScheduledPostsAction.php` (MODIFY) | service | batch / request-response | itself, lines 73-75 | exact (self) |
| 12 remaining direct `new PostsyncerClient` / `new SocialreinsClient` sites (MODIFY, grouped) | service / controller | request-response | `PublishToSocialreinsAction.php:454-460`, `SyncScheduledPostsAction.php:73-75` | role-match |
| `tests/Unit/Support/Postsyncer/PublishStateTest.php` (NEW) | test | CRUD + event-driven | `tests/Unit/Support/Postsyncer/MediaUrlResolverTest.php` | exact |
| `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` (NEW) | test (characterization) | request-response / CRUD | `tests/Unit/Actions/Postsyncer/PublishPostActionTest.php` + `PublishPostActionInstrumentationTest.php` | exact |
| `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` (NEW) | test (named invariants) | request-response | named tests in `PublishPostActionTest.php:641,1897` | exact |
| `tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` (NEW) | test (interface fake) | request-response | `tests/Unit/Actions/Pexels/SearchPexelsPhotosActionTest.php` | exact |
| `app/Support/Postsyncer/PlanReconciler.php` (IMPLIED, name at planner discretion, PR 3+) | service / collaborator | transform (plan hash + reconciliation) | `app/Support/Postsyncer/PostPublishPlanner.php`, `app/Support/Postsyncer/LegacyPublishProgress.php` | partial (no dedicated analog) |
| media-resolution extraction (IMPLIED, PR 3+) | service / collaborator | transform / file-I/O | `app/Support/Postsyncer/MediaUrlResolver.php` (already exists — relocate usage, not reimplement) | partial (no new class needed) |

---

## Pattern Assignments

### `app/Contracts/PostsyncerClientContract.php` (contract, request-response)

**Analog:** `app/Contracts/PexelsProvider.php` (exact role + location); `app/Support/Telegram/TelegramClientContract.php` (narrow, documented method surface).

**Imports / namespace pattern** (`app/Contracts/PexelsProvider.php:1-16`):
```php
<?php

namespace App\Contracts;

use App\Data\Pexels\PexelsPhotoData;

interface PexelsProvider
{
    /** @return list<PexelsPhotoData> */
    public function search(string $query, string $orientation, int $perPage): array;

    public function photo(int $id): PexelsPhotoData;

    /** @return array{bytes: string, mime: string} */
    public function download(PexelsPhotoData $photo): array;
}
```

**Narrow documented method pattern** (`app/Support/Telegram/TelegramClientContract.php:5-18`):
```php
interface TelegramClientContract
{
    /**
     * Calls Telegram's getMe, the cheapest way to confirm a bot token
     * actually authenticates and to learn the bot's own @username.
     */
    public function getMe(string $botToken): TelegramGetMeResult;
```
Copy this style: a short interface with one docblock per method, no implementation, no `app/Support/` location (D-10).

**Implementation precedent** (`app/Support/Pexels/HttpPexelsProvider.php:13`):
```php
final class HttpPexelsProvider implements PexelsProvider
```

**Concrete method surface to declare** (D-12 — only what publish Actions call today): copy signatures verbatim from `app/Support/Postsyncer/PostsyncerClient.php:52-526`; the publish Action call sites are `PublishPostAction.php:121,564,771,1386,1551,1896` and `PublishVideoAction.php:92,451,888`. Do **not** mirror all 12 public client methods if only a subset is used. The config-bearing/factory seam is planner discretion (Open Question 1); keep `PostsyncerConfig` out of the interface's responsibilities unless the factory method needs it.

---

### `app/Contracts/SocialreinsClientContract.php` (contract, request-response + factory)

**Analog:** `app/Contracts/PexelsProvider.php` (location), `app/Support/Telegram/TelegramClientContract.php` (method documentation), `app/Support/Socialreins/SocialreinsClient.php` (signatures and the per-language seam).

**Current per-language construction that D-11's factory must replace** (`app/Support/Socialreins/SocialreinsClient.php:21-30`):
```php
public function __construct(
    private readonly SocialreinsConfig $config,
    private readonly string $language,
    // Provider HTTP outcomes (timeouts, 5xx) become first-class publish
    // events (D-04). Both params are optional with a nullsafe guard so
    // every existing construction site compiles and behaves unchanged;
    // the publish Actions pass their recorder + workspace id.
    private readonly ?PublishEventRecorder $recorder = null,
    private readonly ?int $workspaceId = null,
) {}
```

**Public methods to narrow from** (`app/Support/Socialreins/SocialreinsClient.php:38-147`): `createGroup`, `group`, `retryGroup`, `lookupKey`, `deletePost`, `post`, `updatePost` — declare only those the publish Actions call.

**Per-language call sites the factory must cover** (`app/Actions/Socialreins/PublishToSocialreinsAction.php:454-460`):
```php
$client = new SocialreinsClient(
    SocialreinsConfig::fromWorkspace($row->workspace),
    $row->language,
    // Provider HTTP outcomes of the run's group retry become events.
    $this->recorder,
    $row->workspace_id,
);
```
Other sites: `PublishVideoAction.php:92-98`, `PublishToSocialreinsAction.php:539`, `ReconcileSocialreinsGroupsAction.php:62`, `ResolveSocialreinsGroupAction.php:34`, `TakeDownSocialreinsAction.php:117`, `RescheduleSplitPostAction.php:160,247`. Keep the recorder + `workspaceId` pass-through (Phase 1 behavior).

---

### `app/Support/Postsyncer/PublishState.php` (service / collaborators, CRUD + event-driven)

**Analog:** `app/Support/Postsyncer/LegacyPublishProgress.php` for the final-class shape; the actual bodies come verbatim from the two orchestrators. This is the highest-value assignment — move code, do not rewrite.

**Class shape** (`app/Support/Postsyncer/LegacyPublishProgress.php:1-15`):
```php
namespace App\Support\Postsyncer;

final class LegacyPublishProgress
{
    private const MISSING_ACCOUNT_MARKER = 'No account id mapped for platform ';

    /**
     * Older publishers could upload media before discovering a missing account
     * mapping. Those records are safe to repair because no create was sent.
     *
     * @param  array<string, mixed>|null  $progress
     */
    public static function isMissingAccountFailure(?string $error, ?array $progress): bool
```

**Import block to copy from** (`app/Actions/Postsyncer/PublishPostAction.php:1-27`) — subset needed by the extracted methods:
```php
use App\Data\Observability\PublishEventData;
use App\Jobs\PublishPostJob;                       // LEASE_SECONDS — post path only
use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\LegacyPublishProgress;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
```

**Constructor injection pattern** (D-04; copy the concrete-default style from `PublishPostAction.php:31-38`):
```php
public function __construct(
    private readonly PostPublishPlanner $planner,
    // The publish-event seam (D-06). A concrete default keeps direct
    // construction sites ... working unchanged.
    private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
) {}
```
`PublishState` receives config + workspace + recorder by constructor injection when built in `handle()` (D-04); it is a **concrete class**, not a contract and not container-bound (D-08).

**Duplicate-delivery guard — identical in both orchestrators** (`PublishPostAction.php:80-84`, `PublishVideoAction.php:61-65`):
```php
// A duplicate delivery after finalization must not create another
// PostSyncer post.
if ($post->publish_state === 'succeeded' && $this->hasExistingPublicGroup($post)) {
    return;
}
```
`hasExistingPublicGroup` bodies: `PublishPostAction.php:3262-3277`, `PublishVideoAction.php:1116-1131` — both reduce to `$subject->postsyncer['groups']` + `hasExistingPostId($group['post_id'] ?? null)`. Consolidate into one path-aware method (D-03/D-06).

**Fail-closed plan-hash check** (`PublishPostAction.php:3340-3346`; video equivalent `PublishVideoAction.php:1722-1728`):
```php
if ($currentPlan['hash'] !== $plan['hash']
    || $currentPlan['groups'] !== $plan['groups']) {
    throw new PostsyncerException(
        'The post changed while the PostSyncer publish was running. '
        .'Retry requires a new publish plan.'
    );
}
```
The video message says `'The video changed while...'` — keep the path-specific message verbatim. There are ≥8 such hash comparisons per Action; inventory all before moving (Pitfall 2).

**Progress RMW inside `DB::transaction` — post (with lease checks)** (`PublishPostAction.php:3364-3400`):
```php
private function saveProgressForRun(
    Post $post,
    array $progress,
    string $runToken,
    ?string $leaseId = null,
): bool {
    return DB::transaction(function () use ($post, $progress, $runToken, $leaseId): bool {
        $lockedPost = Post::query()
            ->whereKey($post->getKey())
            ->lockForUpdate()
            ->first();

        if ($lockedPost === null
            || (! $this->runTokenMatches($lockedPost->publish_progress, $runToken)
                && ! ($lockedPost->publish_progress === null
                    && $lockedPost->publish_state === 'running'))
            || ($lockedPost->approval_state ?? 'approved') !== 'approved'
            || ($leaseId !== null && $lockedPost->publish_lease_id !== $leaseId)
            || ($leaseId !== null
                && ($lockedPost->publish_claimed_at === null
                    || $lockedPost->publish_claimed_at->isBefore(now()->subSeconds(PublishPostJob::LEASE_SECONDS))))) {
            return false;
        }
        ...
        $lockedPost->forceFill([
            'publish_progress' => $progress,
            'publish_claimed_at' => $leaseId === null ? $lockedPost->publish_claimed_at : now(),
        ])->save();
```

**Same checkpoint — video (no lease columns)** (`PublishVideoAction.php:1786-1805`):
```php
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
```
**Path-awareness is mandatory:** `Post` has `publish_claimed_at` / `publish_lease_id` (`app/Models/Post.php:40-41,103-105,126-127`); `Video` has only `publish_progress` (`app/Models/Video.php:38,89,108`). Branch on subject type inside `PublishState`; never add a uniform lease step.

**Run-token check — verbatim from both** (`PublishPostAction.php:3521-3534`, `PublishVideoAction.php:1899-1912`):
```php
private function hasRunToken(?array $progress): bool
{
    return is_string($progress['run_token'] ?? null)
        && trim($progress['run_token']) !== '';
}

private function runTokenMatches(?array $progress, string $runToken): bool
{
    return $this->hasRunToken($progress)
        && hash_equals((string) $progress['run_token'], $runToken);
}
```

**Progress JSON shape at run start — verbatim** (`PublishPostAction.php:3552-3563`, identical at `PublishVideoAction.php:2007-2018`):
```php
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
```

**Recorder emission must happen AFTER the transaction** — copy the helper and its docblock (`PublishPostAction.php:478-512`):
```php
/**
 * Checkpoint-stage event for one committed progress checkpoint (D-04).
 * Must be called only AFTER the checkpoint's DB::transaction returned —
 * never inside it (D-07). Payload carries the group key, completed
 * count, and the persisted phase: ids, counts, and statuses only.
 */
private function recordCheckpointEvent(
    Post $post, string $groupKey, int $completedCount,
    array $progress, ?string $jobId, ?string $operationId, string $runToken,
): void {
    $this->recorder->record(PublishEventData::checkpoint(
        workspaceId: $post->workspace_id,
        ...
        payload: [
            'group' => $groupKey,
            'completed' => $completedCount,
            'phase' => is_array($progress['current'] ?? null)
                ? ($progress['current']['phase'] ?? null) : 'completed',
        ],
    ));
}
```
Recorder's own rule (`app/Support/Observability/PublishEventRecorder.php:18-25`):
```php
 * D-07 ordering contract:
 *  - The log line ALWAYS fires first, before the DB write, so the forensic
 *    trail survives any database failure or publish-transaction rollback.
 *  - The DB row is written best-effort. Callers must invoke record() only
 *    AFTER their DB::transaction closures have returned (never inside one);
```

**Canonical hashing — move verbatim, changing only `self::` to `$this->` if you drop `static`** (`PublishPostAction.php:4051-4076`; video twin `PublishVideoAction.php:2465-2490` uses `$this->`):
```php
private static function canonicalJson(array $value): string
{
    return json_encode(self::canonicalValue($value), JSON_THROW_ON_ERROR);
}

private static function canonicalValue(mixed $value): mixed
{
    if (! is_array($value)) { return $value; }
    if (array_is_list($value)) {
        return array_map(fn (mixed $item): mixed => self::canonicalValue($item), $value);
    }
    $canonical = [];
    foreach ($value as $key => $item) {
        $canonical[(string) $key] = self::canonicalValue($item);
    }
    ksort($canonical);
    return $canonical;
}
```
Byte-identical output is an invariant — do not "clean up" key ordering (`Pitfall 8`). D-05 names the class `PublishState`; D-08 forbids making it a contract.

---

### `app/Providers/AppServiceProvider.php` (provider, DI bindings)

**Analog:** itself, lines 36-53. Add two `->bind()` lines in `register()`.

**Existing binding block to extend** (`app/Providers/AppServiceProvider.php:38-46`):
```php
$this->app->singleton(CurrentWorkspace::class);
$this->app->singleton(CurrentApiToken::class);
$this->app->bind(LinkResolverContract::class, ProcessLinkResolver::class);
$this->app->bind(AiProviderVerifierContract::class, HttpAiProviderVerifier::class);
$this->app->bind(AiTranscriptionClientContract::class, OpenAiTranscriptionClient::class);
$this->app->bind(AiCompletionClientContract::class, HttpAiCompletionClient::class);
$this->app->bind(AiVisionCompletionClientContract::class, HttpAiCompletionClient::class);
$this->app->bind(TelegramClientContract::class, HttpTelegramClient::class);
$this->app->bind(PublishErrorContext::class, SentryPublishErrorContext::class);
```
Use these stateless `Class::class, Class::class` bindings. **Do not copy** the closure at lines 47-52:
```php
$this->app->bind(PexelsProvider::class, function ($app): PexelsProvider {
    $workspace = $app->make(CurrentWorkspace::class)->get();
    abort_if($workspace === null, 404, 'No current workspace.');
    return new HttpPexelsProvider(PexelsConfig::fromWorkspace($workspace));
});
```
It aborts on queue workers, where `CurrentWorkspace` is unset (Pitfall 3). Derive config from the publishable's `workspace` inside `handle()` as today (`PublishPostAction.php:115-117`).

---

### `app/Actions/Postsyncer/PublishPostAction.php` (service / orchestrator, CRUD)

**Analog:** itself as the before-state (`lines 29-127`), plus `app/Actions/Pexels/SearchPexelsPhotosAction.php:9-16` as the thin target.

**Thin Action target** (`app/Actions/Pexels/SearchPexelsPhotosAction.php:9-16`):
```php
class SearchPexelsPhotosAction
{
    /** @return list<PexelsPhotoData> */
    public function handle(SearchPexelsPhotosData $data, PexelsProvider $provider): array
    {
        return $provider->search($data->query, $data->orientation, $data->perPage);
    }
}
```
**Constructor defaults that must keep working** (`PublishPostAction.php:31-38`):
```php
public function __construct(
    private readonly PostPublishPlanner $planner,
    // The publish-event seam (D-06). A concrete default keeps direct
    // construction sites ... working unchanged — instrumentation must not change call sites.
    private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
) {}
```
Existing tests construct with only the planner: `tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:88` → `new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));` (also `PublishPostActionInstrumentationTest.php:89`). New constructor params for `PublishState` or the client contracts **must** have concrete defaults so these keep compiling (Pitfall 4).

**Guard call site to replace** (`PublishPostAction.php:80-84`, quoted above) → single `PublishState` call. **Event recording call site to preserve** (`PublishPostAction.php:105-114`):
```php
// D-07: claimPost()'s transaction has returned — the claim event
// is recorded outside it. Observation only: behavior unchanged.
$this->recorder->record(PublishEventData::claim(
    workspaceId: $post->workspace_id,
    publishableType: $post::class,
    publishableId: (int) $post->getKey(),
    jobId: $jobId,
    operationId: $operationId,
    runToken: $runToken,
));
```
**Client construction to replace with injected seam** (`PublishPostAction.php:121-127`):
```php
$client = new PostsyncerClient(
    $config,
    rateLimitWaitSeconds: PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
    // Provider HTTP outcomes of the publish run become events.
    recorder: $this->recorder,
    workspaceId: $post->workspace_id,
);
```
Post-only methods that stay in this orchestrator (or a later collaborator): `claimPost` (`:2629`), `lockTelegramRequest`, `finalizeSuccess`, `rebaseRetryToPublishNow`, `repairAccountMapping`, `storePartialRecovery`, `updateTelegramPostRequests` (`:3512`).

---

### `app/Actions/Postsyncer/PublishVideoAction.php` (service / orchestrator, CRUD)

**Analog:** itself (`lines 23-32, 37-108`), plus the same thin-Action target.

**Constructor defaults** (`PublishVideoAction.php:25-32`):
```php
public function __construct(
    private readonly VideoPublishPlanner $planner,
    private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
) {}
```
**Guard + run-start** (`PublishVideoAction.php:61-69`):
```php
// A duplicate delivery after finalization must not create another
// PostSyncer post.
if ($video->publish_state === 'succeeded' && $this->hasExistingPublicGroup($video)) {
    return;
}

if (! $this->startRun($video, $runToken)) {
    return;
}
```
`startRun` (`:1735-1777`) is the video equivalent of `claimPost` but locks `Workspace` + `Video` rows only — **no lease columns**. Keep it video-specific (D-06). Preserve the claim event at `:71-80` and client construction at `:92-98`.

---

### `app/Support/Postsyncer/PostsyncerClient.php` and `app/Support/Socialreins/SocialreinsClient.php` (services, request-response)

**Analog:** `app/Support/Pexels/HttpPexelsProvider.php:13` (`final class HttpPexelsProvider implements PexelsProvider`) and `app/Support/Telegram/HttpTelegramClient.php:10`.

```php
final class HttpTelegramClient implements TelegramClientContract
```
Copy the `implements` style. Add `implements PostsyncerClientContract` / `implements SocialreinsClientContract`; add the D-11 factory method (`forLanguage()`/`withLanguage()`) that returns a new per-language client carrying the existing `recorder` + `workspaceId` (see `SocialreinsClient.php:21-30`). Keep `rateLimitWaitSeconds` and provider-HTTP event behavior unchanged — Phase 2 is behavior-preserving.

---

### `app/Actions/Socialreins/PublishToSocialreinsAction.php`, `app/Actions/Postsyncer/SyncScheduledPostsAction.php`, and the remaining 12 direct-client sites (services, request-response / batch)

**Analog:** themselves.

**Per-workspace client cache to inject through the seam** (`SyncScheduledPostsAction.php:71-75`):
```php
foreach ($this->checksForThisRun($askable) as $check) {
    $record = $check['record'];
    $client = $clients[$record->workspace_id] ??= new PostsyncerClient(
        PostsyncerConfig::fromWorkspace($record->workspace),
    );
```
**Full site inventory** (24 total, from grep): `PublishPostAction.php:121,564,771,1386,1551,1896`; `PublishVideoAction.php:92,451,888`; `SyncScheduledPostsAction.php:73`; `ReschedulePostAction.php:97`; `VideoRescheduleAction.php:76`; `ReconcileVideoGroupsDeletedAction.php:58`; `PublishToSocialreinsAction.php:454,539`; `ReconcileSocialreinsGroupsAction.php:62`; `ResolveSocialreinsGroupAction.php:34`; `TakeDownSocialreinsAction.php:117`; `RescheduleSplitPostAction.php:160,247`; `TakeDownPostsyncerGroupsAction.php:27`; `PostsyncerSettingsController.php:100,132`; `PostsController.php:352`. ARCH-03 requires the contracts cover these; D-12 keeps them narrow — migrate incrementally so suites stay green after each PR (D-14/D-19).

---

### `tests/Unit/Support/Postsyncer/PublishStateTest.php` (test, CRUD + event-driven)

**Analog:** `tests/Unit/Support/Postsyncer/MediaUrlResolverTest.php:17-29` (class-based Pest, `RefreshDatabase`, `setUp()` builds the collaborator) and `tests/Unit/Support/Observability/PublishEventRecorderTest.php:17-30,122-148`.

**Test class skeleton** (`MediaUrlResolverTest.php:17-29`):
```php
namespace Tests\Unit\Support\Postsyncer;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaUrlResolverTest extends TestCase
{
    use RefreshDatabase;

    private MediaUrlResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new MediaUrlResolver;
    }
```
**Event assertions with the publish channel** (`PublishEventRecorderTest.php:17-30`):
```php
use Tests\Concerns\FakesPublishChannel;

class PublishEventRecorderTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recorder = new PublishEventRecorder;
        $this->fakePublishChannel();
    }
```
Cover both `Post` and `Video` shapes in this one class (D-06), including a test that post lease checks do not fire for video (Pitfall 1).

---

### `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` (test, characterization)

**Analog:** `tests/Unit/Actions/Postsyncer/PublishPostActionTest.php` (65 `Http::fake` sites) and `PublishPostActionInstrumentationTest.php`.

**Golden-test shape** (`PublishPostActionInstrumentationTest.php:85-91,97-149`):
```php
protected function setUp(): void
{
    parent::setUp();

    $this->action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
    $this->fakePublishChannel();
}

public function test_successful_publish_emits_claim_checkpoints_and_succeeded_finalize_in_stage_order(): void
{
    Http::fake([...]);
    $workspace = Workspace::factory()->create();
    $this->configureWorkspace($workspace);
    $post = Post::factory()->for($workspace)->create($this->postAttributes());

    $this->action->handle($post, ['confirm_ask' => false], runToken: 'run-token-42', jobId: 'job-42', attempt: 1);

    $post->refresh();
    $this->assertSame('succeeded', $post->publish_state);
    $stages = $this->publishEventStages();
    $this->assertSame(['claim', 'checkpoint', 'checkpoint', 'checkpoint', 'finalize'], $stages);
```
Pin observable state (`publish_state`, `publish_error`, the full `publish_progress` JSON shape) plus the provider HTTP call sequence (`Http::recorded`, see `PublishPostActionTest.php:1949`). Choose scenarios from existing test names (D-17/D-20) — publish-now success, poll-then-checkpoint, duplicate-after-success, plan drift, uncertain media/create reconciliation, legacy missing-account repair. Capture **before** the first extraction (Pitfall 7).

---

### `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` (test, named invariants)

**Analog:** `tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:641-681` (duplicate guard) and `:1897-1950` (plan drift).

**Duplicate-delivery invariant — copy verbatim as a named test** (`PublishPostActionTest.php:641-681`):
```php
public function test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure(): void
{
    Http::fake([...successful create + get...]);
    ...
    $this->action->handle($post, ['confirm_ask' => false]);   // first delivery publishes
    Http::fake([
        'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
    ]);
    $this->action->handle($post, ['confirm_ask' => false]);   // duplicate delivery

    $post->refresh();
    $this->assertSame('succeeded', $post->publish_state);
    $this->assertSame('posted', $post->status);
    Http::assertNothingSent();
}
```
**Fail-closed / plan-drift invariant — copy the structure** (`PublishPostActionTest.php:1897-1950`; video twin `PublishVideoActionTest.php:777`): mutate content inside `Http::fake` during create (`Post::query()->whereKey($post->id)->update([...])`), assert `publish_state === 'failed'` with the "changed while" error, then assert recovery via `recoverPlanDrift($post)` restores `succeeded`. D-18 requires exactly these two named tests — a broader invariant suite is out of scope.

---

### `tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` (test, interface fake)

**Analog:** `tests/Unit/Actions/Pexels/SearchPexelsPhotosActionTest.php:12-44`.

**Interface-fake pattern** (`SearchPexelsPhotosActionTest.php:32-43`):
```php
$provider = Mockery::mock(PexelsProvider::class);
$provider->shouldReceive('search')
    ->once()
    ->with('street', 'portrait', 6)
    ->andReturn([$first, $second]);

$photos = (new SearchPexelsPhotosAction)->handle(
    new SearchPexelsPhotosData('street', 'portrait', 6),
    $provider,
);
```
Apply to `PostsyncerClientContract` (and the same pattern in Socialreins Action tests for `SocialreinsClientContract`, including a `shouldReceive('forLanguage')` returning a second mock). Add these alongside — do not rewrite the 102 existing `Http::fake` sites in one PR (D-19 / Pitfall 6).

---

## Shared Patterns

### Authentication / guards
**Source:** `app/Actions/Postsyncer/PublishPostAction.php:80-84`, `PublishVideoAction.php:61-65`.
**Apply to:** `PublishState`, both slim orchestrators.
There is no HTTP auth on this path (queue workers). "Guard" means the duplicate-delivery check quoted in the `PublishState` assignment; keep it verbatim and centralize it so one edit covers both paths.

### Error handling
**Source:** `app/Support/Observability/PublishEventRecorder.php:50-65`, `app/Actions/Postsyncer/PublishPostAction.php:3342-3346,3408-3515`.
**Apply to:** `PublishState`, both orchestrators, all client implementations.
```php
try {
    PublishEvent::create([...$event->toArray(), 'workspace_id' => $event->workspaceId]);
} catch (Throwable) {
    // Swallow: a recorder failure must never fail a publish (D-07).
}
```
Provider/content drift failures use `PostsyncerException` with explicit messages ("The post changed while the PostSyncer publish was running..."); uncertain outcomes set `publish_progress.state = 'uncertain'` and leave operator commands as the only resolution (`recordFailureForRun`, `PublishPostAction.php:3485-3514`).

### Validation
**Source:** `app/Actions/Postsyncer/PublishPostAction.php:3521-3534,3746`, `PublishVideoAction.php:1899-1912,2201`.
**Apply to:** `PublishState` and the golden/invariant tests.
Run tokens use `hash_equals` on a non-empty string; progress shape is checked by `assertProgressShape()` before any resume; plan hash uses `hash('sha256', canonicalJson(...))`. Preserve all three verbatim.

### Dependency inversion / bindings
**Source:** `app/Providers/AppServiceProvider.php:40-46`; `app/Actions/Pexels/SearchPexelsPhotosAction.php:9-16`.
**Apply to:** new contracts, provider, both orchestrators, the 24 client call sites.
Bind stateless classes with `$this->app->bind(Contract::class, Implementation::class);`; constructor-inject; give new Action params concrete defaults so `new PublishPostAction(new PostPublishPlanner(...))` keeps working.

### Event emission (correlation)
**Source:** `app/Data/Observability/PublishEventData.php:42-145`, `app/Support/Observability/PublishEventRecorder.php:18-25`, `tests/Concerns/FakesPublishChannel.php:18-72`.
**Apply to:** `PublishState`, both orchestrators, golden + instrumentation + state tests.
Events use named constructors `claim() / checkpoint() / retry() / finalize() / providerHttp()` carrying job id + content id + operation/run token only. `PublishState` emits directly through the injected recorder (D-07), after transactions; tests spy the channel with `FakesPublishChannel::fakePublishChannel()` and assert `publishEventStages()` / `publishEventContexts()`.

### Test bootstrap / layout
**Source:** `tests/Pest.php:17-19`, `tests/TestCase.php:11-19`, `tests/Concerns/FakesPublishChannel.php`.
**Apply to:** every new test file.
Publish-path tests are **class-based Pest** extending `Tests\TestCase` with `use RefreshDatabase;` and real Postgres; run serially. `tests/Pest.php` binds only `Feature` to `TestCase`, so Unit files must extend `Tests\TestCase` explicitly (as all existing publish tests do). `TestCase::setUp()` calls `withoutVite()`.

### Config derivation (workspace tenancy)
**Source:** `app/Support/Postsyncer/PostsyncerConfig.php:32-38`, `PublishPostAction.php:115-117`.
**Apply to:** `PublishState`, client contracts, all worker paths.
```php
public static function fromWorkspace(Workspace $workspace): self
{
    $settings = $workspace->settings ?? [];
    $postsyncer = $settings['postsyncer'] ?? [];
    return new self(is_array($postsyncer) ? $postsyncer : []);
}
```
Never resolve config from `CurrentWorkspace` on a worker.

---

## No Analog Found

Files with no close, dedicated analog in the codebase (planner should use RESEARCH.md patterns and D-13 discretion):

| File | Role | Data Flow | Reason |
|------|------|-----------|--------|
| `app/Support/Postsyncer/PlanReconciler.php` (name at planner discretion; PR 3+) | service / collaborator | transform | No dedicated reconciliation collaborator exists today; the logic is spread across `reconcileMedia`, `reconcileCreateAbsent`, `recoverPlanDrift`, `prepareProgress` in both Actions. Partial building blocks: `PostPublishPlanner.php`, `VideoPublishPlanner.php`, `LegacyPublishProgress.php`. |
| media-resolution extraction (PR 3+) | service / collaborator | transform / file-I/O | `app/Support/Postsyncer/MediaUrlResolver.php` already exists — this is relocation of its call sites behind the orchestrator, not a new class. |

Also note: a Socialreins-specific contract-fake test file is not named in RESEARCH.md's structure, but D-19's pattern (`SearchPexelsPhotosActionTest.php:32-43`) applies to it; planner may add one under `tests/Unit/Actions/Socialreins/`.

---

## Metadata

**Analog search scope:** `app/Contracts`, `app/Support/{Postsyncer,Observability,Socialreins,Telegram,AiProviders,Pexels}`, `app/Providers`, `app/Actions/{Postsyncer,Socialreins,Pexels}`, `app/Models`, `app/Data/Observability`, `tests/{Unit,Feature,Concerns}`, plus `tests/Pest.php` / `tests/TestCase.php`.
**Files scanned:** 26 candidate files; ~20 opened in full or via non-overlapping targeted ranges. All 26 named analog paths verified git-tracked.
**Tracked-source gate:** passed — no mirrored/gitignored paths emitted.
**Pattern extraction date:** 2026-11-30.
