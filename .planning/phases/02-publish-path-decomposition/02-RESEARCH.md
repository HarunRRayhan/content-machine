# Phase 2: Publish Path Decomposition - Research

**Researched:** 2026-11-30
**Domain:** Laravel 13 brownfield refactor — publish-path decomposition (behavior-preserving extraction, shared post/video publish state, interface-bound provider clients, characterization tests)
**Confidence:** HIGH for in-repo facts (source-of-truth files opened and quoted this session); MEDIUM for codebase-audit-derived context; LOW for the handful of design choices left to planner discretion

<user_constraints>
## User Constraints (from CONTEXT.md)

### Locked Decisions

#### Shared publish-state collaborator (ARCH-02)
- **D-01:** Use a dedicated collaborator class under `app/Support/Postsyncer/`, not a trait in
  `app/Concerns/` and not a shared base class the two Actions extend.
- **D-02:** The collaborator owns the `publish_progress` JSON read-modify-write inside the
  transaction — one place reads/checkpoints/saves progress for both paths — **Reversibility:**
  costly — undoing it reintroduces duplicated transaction/write sequencing across both publish
  Actions and their test suites.
- **D-03:** The duplicate-delivery guard (`publish_state === succeeded` + existing public group)
  and the lease/run-token checks live in that same collaborator, called by both orchestrators,
  **Reversibility:** costly — splitting them back out scatters the guard across the post and video
  call sites, which is the drift this phase exists to remove.
- **D-04:** The collaborator receives config, workspace, and the Phase 1 `PublishEventRecorder` by
  constructor injection when built in `handle()`; per-call parameters are not used.
- **D-05:** The collaborator is named `PublishState`, owning lease, progress persistence, and
  guards as one boundary (not `PublishStateMachine`, and not a split `LeaseManager` +
  `ProgressCheckpointer`).
- **D-06:** One path-aware `PublishState` handles both post and video progress shapes internally —
  no post-specific/video-specific adapters — **Reversibility:** costly — splitting into adapters
  changes both Actions' wiring and their test doubles.
- **D-07:** `PublishState` emits the Phase 1 publish events directly through the injected
  `PublishEventRecorder` at the checkpoint points; it does not return event descriptors for the
  Action to record.
- **D-08:** `PublishState` is an internal domain collaborator injected as a concrete class. It is
  not a `app/Contracts` interface and is not bound in a ServiceProvider.

#### Provider client contracts (ARCH-03)
- **D-09:** Introduce two separate interfaces — `PostsyncerClientContract` and
  `SocialreinsClientContract` — not one driver-agnostic publish contract.
- **D-10:** Both contracts live in `app/Contracts/`, bound in `app/Providers/AppServiceProvider.php`
  and constructor-injected into the Actions; do not put them beside the implementations under
  `app/Support/`.
- **D-11:** The SocialReins contract exposes a factory method (`forLanguage()`/`withLanguage()`) on
  the injected base client so Actions derive per-language clients through the injected seam instead
  of calling `new SocialreinsClient($config, $language)` directly, **Reversibility:** costly —
  per-language call sites across the SocialReins publish paths depend on this seam; removing it
  reintroduces concrete construction at those sites.
- **D-12:** The contracts are narrow: declare only the methods publish Actions call today. Add a
  method when a second consumer needs it (interface segregation); do not mirror the full public
  client surface.

#### Extraction sequence and PR pacing (ARCH-01)
- **D-13:** Extract the shared publish state (lease/checkpoint/guards) first; media resolution and
  plan reconciliation follow.
- **D-14:** One extraction per PR, merged sequentially with the full Postsyncer Pest suites green
  before the next extraction starts — no stacked/batch series.
- **D-15:** Land the client contracts as a separate no-behavior-change PR before the state
  extraction (do not bundle them into the first extraction PR).
- **D-16:** Every publish-path PR in the series waits for Harun's explicit in-chat go before merge
  (CLAUDE.md shipping rule); one approval does not cover the whole series.

#### Invariant test strategy (ARCH-04)
- **D-17:** Capture characterization/golden tests of current observable publish behavior before
  the first extraction, and re-run them after every PR — **Reversibility:** costly — the baseline
  has to be regenerated from the original monolith once it has been taken apart.
- **D-18:** Dedicated named tests cover exactly the two invariants ARCH-04 names: the
  duplicate-delivery guard and the fail-closed plan-hash check. A broader invariant suite (lease
  expiry, run-token match, checkpoint rebasing, idempotency keys) is not required by this phase.
- **D-19:** Add interface-faked tests alongside the existing `Http::fake` tests; migrate the
  existing publish-path suites to interface fakes incrementally, one extraction at a time.
- **D-20:** Keep the characterization/golden tests permanently as the regression suite proving the
  extracted orchestrators still behave like the original monolith.

#### Carried forward (not re-decided)
- Phase 1's `PublishEventRecorder` seam stays; the claim/checkpoint/retry/finalize instrumentation
  and provider HTTP events must survive every extraction.
- Direct `new PublishPostAction(...)` / `new PublishVideoAction(...)` call sites must keep working —
  Phase 1 used concrete constructor defaults specifically for this.
- `publish_progress` stays a JSON column in Phase 2; normalization is PUB-01 in Phase 3.
- PostSyncer↔SocialReins routing rules are untouched in Phase 2 (Phase 4 scope).
- The `docs/superpowers/specs/2026-08-25-postsyncer-in-cm-design.md` "Decisions (locked)" table is
  **non-locked** (user-confirmed) — a historical snapshot and constraints only.
- Operator reconciliation commands (`postsyncer:reconcile-post/-video`, etc.) remain the manual
  path for uncertain outcomes; no new automatic resolution is introduced.

### the agent's Discretion
- Exact collaborator method signatures and internal helper decomposition within the `PublishState`
  boundary (D-01–D-08).
- Exact contract method names and `AppServiceProvider` binding details within D-09–D-12.
- Which specific characterization scenarios make up the golden suite, as long as both ARCH-04
  invariants are explicitly covered (D-17, D-18).

### Deferred Ideas (OUT OF SCOPE)
None — discussion stayed within phase scope. Boundaries explicitly deferred to later phases:
`publish_progress` normalization and per-group fan-out (Phase 3), routing matrix and workspace-scope
guard (Phase 4), and the `publish_driver` cutover flip (project-level operational decision).

</user_constraints>

<phase_requirements>
## Phase Requirements

| ID | Description | Research Support |
|----|-------------|------------------|
| ARCH-01 | Cohesive responsibilities inside `PublishPostAction` (lease claiming, progress checkpointing, plan reconciliation, media resolution) extracted into collaborators under `app/Support/Postsyncer/`, behavior-preserving, one extraction per PR, suites green after each | Verified method inventory of both Actions (verbatim excerpts in Code Examples) shows a large near-duplicate private-method set (`saveProgressForRun`, `recordFailureForRun`, `prepareProgress`, `assertPlanUnchanged`, `planMetadata`, `hasExistingPublicGroup`, `groupKey`, `normalizeOptions`, `canonicalJson`) that is the extraction surface; D-13/D-14 fix order and pacing [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3284-3640; app/Actions/Postsyncer/PublishVideoAction.php:1672-1997] |
| ARCH-02 | Post and video publish paths share one publish-state concern (lease/checkpoint/duplicate-guard machinery) so a fix lands once | Same guard verbatim in both `handle()` entry points [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:80-84; app/Actions/Postsyncer/PublishVideoAction.php:61-65]; critical asymmetry: Post model has lease columns, Video model does not [VERIFIED: app/Models/Post.php:40-41,103-106; app/Models/Video.php:38,89,108] — `PublishState` must be path-aware internally (D-06) |
| ARCH-03 | PostSyncer/SocialReins clients behind `app/Contracts`, bound in a ServiceProvider, constructor-injected into Actions; tests fake the interface, not HTTP | 24 direct `new PostsyncerClient`/`new SocialreinsClient` sites enumerated [VERIFIED: grep over `app/`, corroborated by .planning/codebase/CONCERNS.md:18-22]; `AppServiceProvider` binding precedent exists but is request-scoped via `CurrentWorkspace` [VERIFIED: app/Providers/AppServiceProvider.php:38-52]; 102 `Http::fake` occurrences in the two main Action test suites [VERIFIED: Select-String over tests/] |
| ARCH-04 | Duplicate-delivery guard (`publish_state === succeeded` + existing public group) and fail-closed plan-hash check hold, verified by dedicated tests | Both guard sites quoted verbatim below; plan-hash comparison appears at ≥8 sites per Action [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:1069-1074,1164-1169,1356,1482,1777,1863,2858,3558-3630; app/Actions/Postsyncer/PublishVideoAction.php:1703-1733]; existing named test `test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure` [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:641] |

</phase_requirements>

## Summary

Phase 2 is a **behavior-preserving refactor of the highest-risk code in the repo**, not a feature phase. The two orchestrators are large: `PublishPostAction` is 4,403 lines and `PublishVideoAction` 2,766 lines as of this session (Phase 1 instrumentation added ~200/~180 lines over the audited 4,184/2,583) [VERIFIED: line counts from `Get-Content`, this session; .planning/codebase/CONCERNS.md:12-16]. The extraction surface is not vague: the two files contain a large set of near-identical private methods with the same names and almost the same bodies — `planMetadata`, `assertPlanUnchanged`, `saveProgressForRun`, `recordFailureForRun`, `hasRunToken`, `runTokenMatches`, `prepareProgress`, `assertProgressShape`, `hasExistingPublicGroup`, `groupKey`, `normalizeOptions` — which is exactly the "one fix lands once" concern ARCH-02 names [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3284-3640; app/Actions/Postsyncer/PublishVideoAction.php:1672-1997].

The single most important asymmetry the planner must design around: **the post path has lease state, the video path does not.** `Post` casts and fills `publish_claimed_at` and `publish_lease_id` [VERIFIED: app/Models/Post.php:40-41,103-106], while `Video` has only `publish_progress` [VERIFIED: app/Models/Video.php:38,89,108]. Phase 1 already concluded videos carry no lease machinery and no lease-expiry event hook [CITED: .planning/phases/01-publish-observability-monitoring/01-RESEARCH.md:705-709]. So D-06's "one path-aware `PublishState`, no adapters" means a single class that branches internally on post/video — lease checks must be conditional, not a universal step. The shared duplicate-delivery guard and fail-closed hash check are verbatim identical in intent and live in multiple places per Action, including both `handle()` entry points and `prepareProgress`/`reconcile*` paths [VERIFIED: excerpts in Code Examples].

The second design pressure is dependency inversion on workers. There are 24 concrete client-construction sites across the app [VERIFIED: grep over `app/`], and the existing `AppServiceProvider` precedent binds `PexelsProvider` through a closure that resolves `CurrentWorkspace` and aborts when it is null [VERIFIED: app/Providers/AppServiceProvider.php:47-52] — an HTTP-only pattern that would break queue workers. Combined with the carried-forward constraint that direct `new PublishPostAction(new PostPublishPlanner(...))` call sites must keep working [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:88; PublishVideoActionTest.php:90], the contracts must be designed as a config-bearing/factory seam with safe defaults, not a naive singleton binding. That is the largest open question for planning.

**Primary recommendation:** Capture the golden/invariant tests first (PR 0), land the two narrow client contracts as a no-behavior-change PR with a factory-style seam that survives worker context and direct construction (PR 1), then extract `PublishState` as one concrete, path-aware collaborator with conditional lease behavior and internal recorder emission (PR 2), then media resolution and plan-reconciliation collaborators (PR 3+), one PR at a time with the full suites green and Harun's explicit in-chat go before each merge.

## Architectural Responsibility Map

| Capability | Primary Tier | Secondary Tier | Rationale |
|------------|-------------|----------------|-----------|
| Lease claim / expiry checks | API / Backend (queue worker) | Database / Storage (row lock) | Post-only lease columns (`publish_claimed_at`, `publish_lease_id`) are guarded with `lockForUpdate()` inside `DB::transaction` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3364-3399] |
| Progress checkpoint persistence | API / Backend (collaborator) | Database / Storage | `publish_progress` is a JSON column read-modify-written inside transactions; D-02 puts this in `PublishState` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3393-3396; app/Actions/Postsyncer/PublishVideoAction.php:1801] |
| Duplicate-delivery guard | API / Backend (collaborator) | Database / Storage (state + `postsyncer` JSON) | Guard is `publish_state === 'succeeded'` + existing public group, identical in both `handle()` methods [VERIFIED: verbatim quotes below] |
| Fail-closed plan-hash check | API / Backend (collaborator) | — | `assertPlanUnchanged()` recomputes the plan and refuses a changed hash/group set [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3315-3355; app/Actions/Postsyncer/PublishVideoAction.php:1703-1733] |
| Media resolution | API / Backend (collaborator) | Storage (signed Drive URLs) | `MediaUrlResolver` is an existing collaborator under `app/Support/Postsyncer/`; D-13 extracts it after state [VERIFIED: file exists, app/Support/Postsyncer/MediaUrlResolver.php; .planning/codebase/INTEGRATIONS.md:16] |
| Provider HTTP calls (PostSyncer / SocialReins) | API / Backend (integration layer) | External SaaS | Clients sit at the integration boundary and currently are constructed directly in Actions [VERIFIED: 24 `new ...Client` sites] |
| Publish-event emission | API / Backend (recorder seam) | Database / Storage + stderr | `PublishEventRecorder` writes the JSON log line first, then a best-effort DB row, explicitly forbidding calls inside transactions [VERIFIED: app/Support/Observability/PublishEventRecorder.php:18-25,41-65] |
| Orchestration | API / Backend (`PublishPostAction` / `PublishVideoAction`) | — | Both remain the public entry points; D-13/D-14 slim them into orchestrators |
| Tests / golden regression suite | API / Backend (Pest) | Database / Storage (real Postgres) | Existing suites are HTTP-fake-heavy; D-17/D-19/D-20 add golden + interface-faked layers [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php, PublishVideoActionTest.php] |

## Standard Stack

No new runtime packages are introduced by this phase — it is extraction, wiring, and tests only [VERIFIED: CONTEXT.md phase boundary lines 9-19; ]. The stack below is the existing verified project stack.

### Core

| Library | Version | Purpose | Why Standard |
|---------|---------|---------|--------------|
| PHP / Laravel | PHP ^8.3 (local CLI 8.5.11), Laravel ^13.17 | Backend, Actions, queue workers | [VERIFIED: .planning/codebase/STACK.md:11-13,31-33; local `php --version` this session] |
| Pest + pest-plugin-laravel | ^5.1 | All publish-path tests, golden suite, interface fakes | [VERIFIED: .planning/codebase/STACK.md:40-42; `vendor/bin/pest` present this session] |
| Larastan / PHPStan | ^3.9, level 7 | Static gate after each extraction | [VERIFIED: .planning/codebase/STACK.md:44-46; CLAUDE.md:65-71] |
| Laravel Pint | ^1.27 | Style gate after each extraction | [VERIFIED: .planning/codebase/STACK.md:46; CLAUDE.md:69] |
| PostgreSQL | production + dedicated test DB | `lockForUpdate`, JSONB progress, real migrations in tests | [VERIFIED: .planning/codebase/TESTING.md:23; CLAUDE.md:73-74] |

### Supporting

| Library | Version | Purpose | When to Use |
|---------|---------|---------|-------------|
| `PublishEventRecorder` (in-repo) | Phase 1 | The single instrumentation seam `PublishState` emits through (D-07) | Every checkpoint point [VERIFIED: app/Support/Observability/PublishEventRecorder.php:27-66] |
| `LegacyPublishProgress` (in-repo) | existing | Consolidated by `PublishState`, not reimplemented | Legacy missing-account repair [VERIFIED: app/Support/Postsyncer/LegacyPublishProgress.php:5-50] |
| `PostPublishPlanner` / `VideoPublishPlanner` | existing | Plan builders whose hash feeds the fail-closed check | Plan reconciliation collaborator (D-13) [VERIFIED: app/Support/Postsyncer/PostPublishPlanner.php, VideoPublishPlanner.php exist] |
| `MediaUrlResolver` | existing | Media resolution collaborator to extract after state | D-13 second/third PR [VERIFIED: app/Support/Postsyncer/MediaUrlResolver.php exists] |
| Mockery | ^1.6 | Interface fakes for the new contracts (D-19) | Alongside existing `Http::fake` tests [VERIFIED: .planning/codebase/STACK.md:42; .planning/codebase/TESTING.md:82-97] |
| Existing contract precedents | `PexelsProvider`, `TelegramClientContract`, AI contracts | Binding/model for D-09–D-12 | [VERIFIED: app/Contracts/PexelsProvider.php; app/Providers/AppServiceProvider.php:40-52] |

### Alternatives Considered

| Instead of | Could Use | Tradeoff |
|------------|-----------|----------|
| Dedicated `PublishState` class (D-01) | Trait in `app/Concerns/` or shared base Action class | Locked out by D-01 — both scatter the guard and reintroduce drift |
| One path-aware `PublishState` (D-06) | Post/video adapters behind an interface | Locked out by D-06 — adapters change both Actions' wiring and test doubles |
| Two narrow contracts (D-09) | One driver-agnostic publish contract | Locked out by D-09 |
| Interface fakes added alongside HTTP fakes (D-19) | Rewrite all 102 `Http::fake` sites at once | D-19 requires incremental migration; a big-bang rewrite would break the "suites green after each PR" rule |

**Installation:** none — no `composer require` / `npm install` in this phase [VERIFIED: CONTEXT.md boundary lines 9-19].

## Package Legitimacy Audit

> No external package is installed in Phase 2, so the Package Legitimacy Gate does not change any recommendation. The seam supports npm/pypi/crates only; the project's Composer ecosystem is out of its scope (as recorded in Phase 1 research [CITED: .planning/phases/01-publish-observability-monitoring/01-RESEARCH.md:193-199]).

| Package | Registry | Age | Downloads | Source Repo | Verdict | Disposition |
|---------|----------|-----|-----------|-------------|---------|-------------|
| none | — | — | — | — | — | No new packages in this phase |

**Packages removed due to [SLOP] verdict:** none
**Packages flagged as suspicious [SUS]:** none

## Architecture Patterns

### System Architecture Diagram

```text
                         Railway `publishing` / `postsyncer` queue worker
  ┌───────────────┐   ┌────────────────────────────────────────────────────────────────┐
  │ PublishPostJob│   │ PublishPostAction  /  PublishVideoAction  (thin orchestrators)  │
  │ PublishVideoJob──►│  handle(): normalize options → guard → claim → plan → per-group │
  └───────────────┘   └───────┬──────────────────┬───────────────────┬──────────────────┘
                              │                  │                   │
                              ▼                  ▼                   ▼
              ┌───────────────────────────┐  ┌──────────────┐  ┌──────────────────────┐
              │ PublishState (D-01..D-08) │  │ Planners     │  │ MediaUrlResolver     │
              │ path-aware, concrete,     │  │ plan/hash    │  │ (D-13, later PR)     │
              │ NOT a contract            │  │ (D-13)       │  └──────────────────────┘
              │ • duplicate guard         │  └──────────────┘
              │ • lease/run-token checks  │
              │ • progress RMW in tx      │
              │ • emits events directly   │
              └───────┬───────────┬───────┘
                      │           │
            log line  │           │  DB row / row lock
            (always,  │           ▼
             D-07)    │   PostgreSQL: publish_progress (JSON), publish_state,
                      │   publish_claimed_at + publish_lease_id (POST ONLY),
                      │   postsyncer.groups
                      ▼
        PublishEventRecorder ──► publish_events table + `publish` stderr channel
                      │
                      │  provider HTTP outcome events (Phase 1, must survive)
                      ▼
  ┌──────────────────────────────────────────────────────────────────────────────────┐
  │ Client contracts (D-09..D-12) — app/Contracts, bound in AppServiceProvider     │
  │   PostsyncerClientContract ──► PostsyncerClient  ──► PostSyncer API             │
  │   SocialreinsClientContract ──► SocialreinsClient (+ forLanguage factory) ──►   │
  │                                                        SocialReins API         │
  │   Tests fake THESE interfaces; Http::fake tests remain as a parallel layer     │
  └──────────────────────────────────────────────────────────────────────────────────┘
                      ▲
                      │ injected (constructor)
              PublishPostAction / PublishVideoAction

  Operator path (unchanged): postsyncer:reconcile-post/-video, recover/rebase commands
  remain the manual resolution for uncertain outcomes [CITED: docs/guides/postsyncer.md:86-170]
```

### Recommended Project Structure

```text
app/
├── Contracts/
│   ├── PostsyncerClientContract.php          # NEW (D-09/D-10), narrow: publish Action methods only
│   └── SocialreinsClientContract.php         # NEW (D-09/D-10), includes forLanguage factory (D-11)
├── Providers/
│   └── AppServiceProvider.php                # MODIFY: worker-safe bindings for both contracts
├── Support/Postsyncer/
│   ├── PublishState.php                      # NEW (D-01..D-08), concrete, path-aware, not bound
│   ├── (existing PostPublishPlanner, VideoPublishPlanner, MediaUrlResolver,
│   │    LegacyPublishProgress, PostsyncerConfig, PublishGroup, ...)
├── Actions/Postsyncer/
│   ├── PublishPostAction.php                 # SLIM: orchestrator over collaborators
│   └── PublishVideoAction.php                # SLIM: orchestrator over collaborators
tests/
├── Unit/Support/Postsyncer/
│   └── PublishStateTest.php                  # NEW: shared state, both post and video shapes
├── Unit/Actions/Postsyncer/
│   ├── PublishPathGoldenTest.php             # NEW (D-17/D-20), permanent characterization suite
│   ├── PublishInvariantsTest.php             # NEW (D-18): guard + fail-closed hash, named tests
│   ├── PublishPostActionContractFakeTest.php # NEW (D-19): fakes PostsyncerClientContract
│   ├── PublishPostActionTest.php             # EXISTING (65 Http::fake sites) — keep green
│   ├── PublishVideoActionTest.php            # EXISTING (37 Http::fake sites) — keep green
│   ├── PublishPostActionInstrumentationTest.php # EXISTING — keep green
│   └── PublishVideoActionInstrumentationTest.php # EXISTING — keep green
```

### Pattern 1: `PublishState` — one path-aware collaborator, built in `handle()`

**What:** A concrete class under `app/Support/Postsyncer/` (D-01, D-05, D-08). It owns the duplicate-delivery guard, the lease/run-token checks (post path only), the `publish_progress` read-modify-write inside `DB::transaction`, and direct event emission through the injected `PublishEventRecorder` (D-02/D-03/D-07). It receives config, workspace, and the recorder by constructor injection when the Action builds it in `handle()` (D-04); no per-call parameters for those. It branches internally on `Post` vs `Video` (D-06) — no adapters, no base class.

**When to use:** The shared extraction (PR 2, after the contract PR per D-15).

**Verified extraction surface** (verbatim method signatures from the two Actions — each appears in Code Examples below): `planMetadata`, `assertPlanUnchanged`, `saveProgressForRun`, `recordFailureForRun`, `hasRunToken`, `runTokenMatches`, `prepareProgress`, `assertProgressShape`, `hasExistingPublicGroup`, `groupKey`, `normalizeOptions`, `canonicalJson` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3284-4071; app/Actions/Postsyncer/PublishVideoAction.php:1672-2516]. Post-only neighbours that stay in the post orchestrator or a later collaborator: `claimPost`, `lockTelegramRequest`, `finalizeSuccess`, `rebaseRetryToPublishNow`, `repairAccountMapping`, `storePartialRecovery`, `updateTelegramPostRequests` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:94,2629,2816,2826,3027,3364-3515]. Video-only: `startRun` (no lease columns) [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:1735-1777].

**Example skeleton** (only values quoted verbatim in this document appear below; method signatures are planner discretion per D-01–D-08 and flagged where not yet fixed):

```php
// Source: D-01..D-08 in 02-CONTEXT.md + verbatim excerpts in Code Examples below.
// Values 'succeeded', 'run_token', 'plan_hash', 'planned_groups', 'completed_groups',
// 'current', 'state' appear in the quoted guard and prepareProgress bodies below.
final class PublishState
{
    public function __construct(
        // D-04: config + workspace + recorder injected at build time in handle().
        private readonly PostsyncerConfig $config,
        private readonly Workspace $workspace,
        private readonly PublishEventRecorder $recorder,
    ) {}

    // D-03: called by BOTH orchestrators at the top of handle().
    public function alreadySucceeded(Model $subject): bool
    {
        // Path-aware internals: Post has lease columns, Video does not.
        return $subject->publish_state === 'succeeded' && $this->hasExistingPublicGroup($subject);
    }

    // D-02: one read-modify-write inside DB::transaction; run-token/lease fencing
    // copied from the verified saveProgressForRun bodies (post has lease checks;
    // video has no lease columns).
    private function saveProgressForRun(Model $subject, array $progress, string $runToken): bool { /* ... */ }

    // D-07: emit through the injected recorder at checkpoint points, AFTER the
    // transaction returns — never inside it.
}
```

> `[ASSUMED]` The exact method names above beyond the quoted `saveProgressForRun`/`hasExistingPublicGroup`, and the `Model` union parameter type, are planner discretion (D-01–D-08). A PHP union (`Post|Video`) rather than `Model` may be preferable for Larastan level 7 — decide at planning.

### Pattern 2: Client contracts with a worker-safe, direct-construction-compatible seam

**What:** Two narrow interfaces in `app/Contracts/` (D-09/D-10), bound in `AppServiceProvider` (D-10), constructor-injected into publish Actions; tests fake the interface (D-19). The SocialReins contract exposes the per-language factory (D-11). D-12 limits each interface to methods the publish Actions actually call.

**Verified current state:** `PostsyncerClient` public methods are `listWorkspaces`, `listAccounts`, `listAllAccounts`, `uploadFromUrls`, `uploadFilesFromUrls`, `createPost`, `updatePost`, `deletePost`, `getPost`, `getPostWithAccountDetails`, `getPostAnalytics`, `rateLimitRemaining` [VERIFIED: app/Support/Postsyncer/PostsyncerClient.php:52-526]; `SocialreinsClient` public methods are `createGroup`, `group`, `retryGroup`, `lookupKey`, `deletePost`, `post`, `updatePost` [VERIFIED: app/Support/Socialreins/SocialreinsClient.php:38-143]. Both clients require a per-workspace config at construction [VERIFIED: PostsyncerClient.php:39-49; SocialreinsClient.php:21-30]. The existing provider binding that resolves `CurrentWorkspace` aborts when null [VERIFIED: app/Providers/AppServiceProvider.php:47-52] — unsafe on workers. Direct Action construction in tests passes only the planner [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:88; PublishVideoActionTest.php:90].

**Recommendation `[ASSUMED]`:** make each contract a **config-bearing factory-style client**: declare `forConfig(PostsyncerConfig $config, ...): PostsyncerClientContract` / `forLanguage(SocialreinsConfig $config, string $language): SocialreinsClientContract` (exact names within D-10/D-11 discretion), bind a stateless implementation in `AppServiceProvider` (no `CurrentWorkspace` lookup), and give the Actions constructor defaults that preserve `new PublishPostAction(new PostPublishPlanner(...))`. This satisfies D-10/D-11, keeps worker context safe, and keeps direct construction working. This is the main Open Question below — the planner should resolve the exact signature before writing tasks.

### Pattern 3: Golden / characterization tests captured before the first extraction

**What:** A permanent regression suite (D-17/D-20) that pins observable behavior of both orchestrators — final `publish_state`, `publish_error`, `publish_progress` shape, and the sequence of provider HTTP calls — so every extraction can be proven behavior-preserving. Two dedicated named tests (D-18) cover exactly the duplicate-delivery guard and the fail-closed plan-hash check.

**Existing named tests to protect and extend** (all currently green per Phase 1 completion): `test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure` [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:641], `test_plan_drift_can_be_recovered_from_the_stored_payload_snapshot` [VERIFIED: PublishPostActionTest.php:1897; PublishVideoActionTest.php:777], `test_failed_create_can_retry_after_content_plan_changes` [VERIFIED: PublishPostActionTest.php:1697], `test_successful_publish_emits_claim_checkpoints_and_succeeded_finalize_in_stage_order` [VERIFIED: PublishPostActionInstrumentationTest.php:97; PublishVideoActionInstrumentationTest.php:200]. Golden scenarios should be selected to cover the monolith's branch surface — publish-now success, poll-then-checkpoint, duplicate-after-success, plan drift, uncertain media/create reconciliation, legacy missing-account repair — drawn from existing test names [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:91,267,572,641,1697,1897,2070,2418,2693,2843; PublishVideoActionTest.php:93,291,710,777,836,905,1146,1330,1442].

**Example:**
```php
// Source: D-17/D-18/D-20 in 02-CONTEXT.md; existing test conventions in TESTING.md:47-73.
// Golden tests are class-based Pest with RefreshDatabase and real Postgres;
// they assert observable state + provider call sequence, not internal method calls.
public function test_golden_post_publish_now_is_behavior_identical_after_extraction(): void
{
    // arrange: Post::factory(), PostsyncerConfig::write(...), Http::fake(...)
    // act:    (new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver)))->handle(...)
    // assert: publish_state, publish_progress payload, and recorded HTTP sequence
}
```

### Pattern 4: PR pacing and gates

**What:** PR 0 = golden + invariant tests; PR 1 = contracts (no behavior change); PR 2 = `PublishState`; PR 3+ = media resolution and plan reconciliation. Full `pest`, `pint --test`, `phpstan` green before each merge; Harun's explicit in-chat go before each publish-path merge (D-14/D-15/D-16) [VERIFIED: CLAUDE.md:98-113; STATE.md:104-107].

**Anti-Patterns to Avoid**

- **A trait in `app/Concerns/` or a shared base Action** — explicitly forbidden by D-01; it re-scatters the guard.
- **Post/video adapters behind an interface for progress state** — forbidden by D-06; they change both Actions' wiring and test doubles.
- **`PublishState` as a contract bound in the container** — forbidden by D-08; it is a concrete internal collaborator.
- **`PublishEventRecorder->record()` inside a `DB::transaction` closure** — violates Phase 1's D-07 hard rule [VERIFIED: app/Support/Observability/PublishEventRecorder.php:18-25]; checkpoint transactions exist at multiple sites [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:1085-1119,3370-3399,3418-3515].
- **Naive `$this->app->bind(Contract::class, ...)` using `CurrentWorkspace`** — the existing Pexels precedent aborts on workers [VERIFIED: app/Providers/AppServiceProvider.php:47-52].
- **Rewriting all `Http::fake` tests in one PR** — D-19 requires incremental migration with suites green after each PR.
- **Changing `canonicalJson`/`groupKey` semantics during extraction** — the fail-closed check compares hashes and group sets [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3296-3305,3340-3346]; a different canonicalization silently invalidates in-flight publishes.
- **Treating video as having a lease** — video has no lease columns [VERIFIED: app/Models/Video.php:38,89,108]; a uniform lease step would misbehave on the video path.

## Don't Hand-Roll

| Problem | Don't Build | Use Instead | Why |
|---------|-------------|-------------|-----|
| Service-container bindings for the two clients | A custom service locator or `app()` calls sprinkled in Actions | `$this->app->bind()` in `AppServiceProvider` following existing contract precedents | Established dependency-inversion boundary [VERIFIED: app/Providers/AppServiceProvider.php:36-53; CLAUDE.md:53-56] |
| Faking provider HTTP in new tests | A new fake HTTP transport | Mockery mocks of the new contracts (`shouldReceive`) alongside existing `Http::fake` | Project's documented mocking pattern [VERIFIED: .planning/codebase/TESTING.md:82-110] |
| Canonical plan hashing | A new `json_encode` ordering routine | Move the existing `canonicalJson`/`canonicalValue` implementation intact (or keep it in the planner) | Hash must remain byte-identical or fail-closed checks break [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:4051-4071; app/Actions/Postsyncer/PublishVideoAction.php:2465-2496] |
| Legacy progress repair | A new repair routine in `PublishState` | Reuse `LegacyPublishProgress::isMissingAccountFailure` / `::markRetryable` | Already consolidated [VERIFIED: app/Support/Postsyncer/LegacyPublishProgress.php:5-50] |
| Publish-event emission | Direct `Log::` / `PublishEvent::create()` calls in the new collaborator | Inject `PublishEventRecorder` and call `record()` after transactions | Single seam, D-07 ordering, workspace id set explicitly [VERIFIED: app/Support/Observability/PublishEventRecorder.php:27-66] |
| Uncertain-outcome resolution | Automatic retry logic added during refactor | Keep the existing operator reconciliation commands | Explicitly carried forward; no automatic resolution in Phase 2 [VERIFIED: CONTEXT.md lines 97-98; docs/guides/postsyncer.md:86-170] |

**Key insight:** Almost every building block already exists in the repo. The work is relocating verified code behind one shared boundary and one interface seam — not inventing new machinery. The only genuinely new design decision is how the config-bearing client contracts are bound and defaulted.

## Runtime State Inventory

> Required for this refactor phase. All five categories answered explicitly.

| Category | Items Found | Action Required |
|----------|-------------|------------------|
| Stored data | `publish_progress` JSON rows on posts/videos carrying `version`, `operation_id`, `run_token`, `options`, `plan_hash`, `planned_groups`, `completed_groups`, `current`, `state` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3553-3563]; `publish_state` enum `['idle','queued','running','succeeded','failed']` on both models [VERIFIED: app/Models/Post.php:65-71; app/Models/Video.php:62-68]; `publish_events` rows from Phase 1 | **No data migration** — additive-only, no schema change in Phase 2 [VERIFIED: CONTEXT.md line 173]. Code-edit only: golden tests must prove extracted RMW writes the same JSON shape. Do not rename keys or change canonical hashing |
| Live service config | Per-workspace encrypted PostSyncer/SocialReins tokens in `settings.postsyncer` / `settings.socialreins`; `publish_driver` switch [VERIFIED: .planning/codebase/INTEGRATIONS.md:15-24; .planning/codebase/STACK.md:74-76] | **None** — contracts are transport seams only; no credential/config key is renamed; `publish_driver` flip is out of scope [VERIFIED: CONTEXT.md lines 18,94] |
| OS-registered state | Railway worker/scheduler process names (`queue`, `scratchpad`, `publishing`/`postsyncer`) keyed by queue names, not Action class names [VERIFIED: .planning/codebase/STACK.md:100-103; ARCHITECTURE.md:118-122] | **None** — no queue name, worker name, or scheduled command signature changes; operator commands keep their signatures [VERIFIED: CONTEXT.md lines 97-98]. Nothing found in this category after inspecting deployment topology |
| Secrets/env vars | No new env vars; ADR-0002 keeps infra tokens in `.secrets/`, integration credentials encrypted per workspace | **None** — no new secret key or env var; recorder payloads must continue carrying ids only [VERIFIED: .planning/codebase/TESTING.md / CONCERNS.md:60-64] |
| Build artifacts / installed packages | PHP source-only changes; no compiled artifact, no package install [VERIFIED: CONTEXT.md boundary lines 9-19] | **None** — no reinstall or artifact regeneration needed |

**Canonical question — after every file is updated, what runtime systems still hold old state?** Answer: in-flight publish rows with a live `run_token`/`plan_hash` continue to be processed by the extracted `PublishState`; correctness is proven by the golden suite against the same JSON shape, not by a data migration [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3553-3639]. No external system stores class/method names.

## Common Pitfalls

### Pitfall 1: Assuming the video path has lease state
**What goes wrong:** A `PublishState` written from the post path enforces lease id / claimed-at checks for both paths, or copies `PublishPostJob::LEASE_SECONDS` into shared logic.
**Why it happens:** The two Actions mirror each other, but the models do not: `Post` has `publish_claimed_at`/`publish_lease_id` [VERIFIED: app/Models/Post.php:40-41,103-106], `Video` has neither [VERIFIED: app/Models/Video.php:38,89,108].
**How to avoid:** Branch inside `PublishState` on subject type; lease checks only for `Post`. D-06 forbids splitting into adapters.
**Warning signs:** video publishes failing on null lease columns; video test suite regressions after PR 2.

### Pitfall 2: Missing one of the many fail-closed hash checks
**What goes wrong:** Extraction moves `assertPlanUnchanged` but leaves a second hash comparison in `reconcileMedia`, `reconcileCreateAbsent`, `reconcileMediaAbsent`, `recoverPlanDrift`, or `prepareProgress` behind in the orchestrator; a later change fixes one and not the other.
**Why it happens:** The hash check is duplicated at ≥8 sites per Action [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:1069,1164,1356,1482,1777,1863,2858,3601-3617; app/Actions/Postsyncer/PublishVideoAction.php:1703-1733 and mirror sites].
**How to avoid:** Inventory every `$progress['plan_hash']` comparison before extraction; put them all behind `PublishState`/the plan-reconciliation collaborator; keep the named invariant test from D-18.
**Warning signs:** a golden plan-drift test passing on one path but failing on the other.

### Pitfall 3: Binding contracts through `CurrentWorkspace` on queue workers
**What goes wrong:** New contract bindings follow the Pexels precedent, which resolves `CurrentWorkspace` and calls `abort_if(null, 404)` [VERIFIED: app/Providers/AppServiceProvider.php:47-52]; on a worker the singleton is unset, so publishes abort.
**Why it happens:** Copying an HTTP-scoped binding into a worker-scoped path.
**How to avoid:** Bind a stateless factory-style implementation; derive config from the publishable's `workspace` inside `handle()` (already done today via `PostsyncerConfig::fromWorkspace($post->workspace)` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:117]).
**Warning signs:** 500/404 aborts in publish worker logs; green HTTP feature tests but failing queue tests.

### Pitfall 4: Breaking direct `new PublishPostAction(...)` call sites
**What goes wrong:** Adding required constructor params for `PublishState` or the client contracts breaks existing tests that construct the Action with only the planner [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:88; PublishVideoActionTest.php:90]; carried-forward decision explicitly forbids this.
**Why it happens:** Constructor injection added without a concrete default.
**How to avoid:** Give new constructor params concrete defaults (the Phase 1 pattern for `PublishEventRecorder` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:31-38]), or resolve through a defaulted factory that does not need per-workspace config at construction.
**Warning signs:** fatal "too few arguments" errors in existing unit tests before any behavior change.

### Pitfall 5: Recorder calls joining checkpoint transactions
**What goes wrong:** `PublishState` emits events while still inside `DB::transaction`; a recorder failure rolls back publish state or event rows appear before the checkpoint commits.
**Why it happens:** Checkpoint sites are the natural place to "record progress."
**How to avoid:** D-07 as a hard rule — the recorder's own docblock says callers must invoke `record()` only after their transaction closures return [VERIFIED: app/Support/Observability/PublishEventRecorder.php:18-25]. Add a test asserting events survive a publish rollback.
**Warning signs:** missing `publish_events` rows after failed publishes; publish exceptions originating from recorder code.

### Pitfall 6: Big-bang migration of 102 HTTP fakes
**What goes wrong:** Rewriting all `Http::fake` sites in the two main Action suites at once (65 + 37 occurrences [VERIFIED: Select-String over tests/, this session]) breaks the "suites green after each PR" rule and produces an unreviewable PR.
**Why it happens:** Treating D-19 as a rewrite rather than an incremental layer.
**How to avoid:** Add interface-faked tests alongside; migrate one extraction at a time; keep old suites green throughout.
**Warning signs:** a single PR touching hundreds of test lines; Harun's review gate delaying the series.

### Pitfall 7: Capturing the golden baseline too late
**What goes wrong:** The baseline is captured after `PublishState` has already changed transaction ordering, so it encodes the refactor rather than the monolith.
**Why it happens:** PR sequencing drift.
**How to avoid:** D-17 — golden tests are PR 0, before the contracts PR (D-15) and the state PR (D-13).
**Warning signs:** no golden test file exists when the first extraction PR opens.

### Pitfall 8: Changing canonical hashing or group keys
**What goes wrong:** Moving `canonicalJson`/`groupKey` into a collaborator changes key ordering or normalization, invalidating stored `plan_hash` values and causing healthy in-flight publishes to fail closed.
**Why it happens:** "Cleaning up" helper code during a move.
**How to avoid:** Move the implementations verbatim [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:4051-4071; app/Actions/Postsyncer/PublishVideoAction.php:2465-2496]; golden tests must include a plan-drift scenario.
**Warning signs:** in-flight publishes failing with "The stored PostSyncer plan no longer matches" [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:1071-1073].

### Pitfall 9: Losing SocialReins per-language construction
**What goes wrong:** A single injected `SocialreinsClient` without the factory method breaks the 6+ per-language `new SocialreinsClient($config, $language)` sites [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:92-98; app/Actions/Socialreins/PublishToSocialreinsAction.php:454-460,539-545; ReconcileSocialreinsGroupsAction.php:62; ResolveSocialreinsGroupAction.php:34; TakeDownSocialreinsAction.php:117; RescheduleSplitPostAction.php:160,247].
**Why it happens:** Over-narrow interface that exposes only one client instance.
**How to avoid:** D-11 factory method on the contract; keep the recorder + workspaceId pass-through that Phase 1 added [VERIFIED: PublishToSocialreinsAction.php:454-460].
**Warning signs:** SocialReins publish tests failing with missing language token or recorder events.

### Pitfall 10: Forgetting the Harun gate per PR
**What goes wrong:** One approval is treated as covering the whole extraction series.
**Why it happens:** Series fatigue.
**How to avoid:** D-16 — each publish-path PR waits for an explicit in-chat go [VERIFIED: CLAUDE.md:98-113; STATE.md:104-107].
**Warning signs:** a second PR merged without its own chat approval.

## Code Examples

> **Verbatim source excerpts** (opened with Read this session). These are the checkable values behind the claims above.

### Duplicate-delivery guard — both orchestrators

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:80-84]
        // A duplicate delivery after finalization must not create another
        // PostSyncer post.
        if ($post->publish_state === 'succeeded' && $this->hasExistingPublicGroup($post)) {
            return;
        }

// [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:61-65]
        // A duplicate delivery after finalization must not create another
        // PostSyncer post.
        if ($video->publish_state === 'succeeded' && $this->hasExistingPublicGroup($video)) {
            return;
        }
```
`hasExistingPublicGroup` itself: `$groups = $post->postsyncer['groups'] ?? null; ... is_array($group) && $this->hasExistingPostId($group['post_id'] ?? null)` [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3262-3277]; video counterpart at [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:1116-1131].

### Fail-closed plan-hash check

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3340-3346]
        if ($currentPlan['hash'] !== $plan['hash']
            || $currentPlan['groups'] !== $plan['groups']) {
            throw new PostsyncerException(
                'The post changed while the PostSyncer publish was running. '
                .'Retry requires a new publish plan.'
            );
        }

// [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:1722-1728]
        if ($currentPlan['hash'] !== $plan['hash']
            || $currentPlan['groups'] !== $plan['groups']) {
            throw new PostsyncerException(
                'The video changed while the PostSyncer publish was running. '
                .'Retry requires a new publish plan.'
            );
        }
```

### Plan hash production (must remain byte-identical)

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3295-3305]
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

// [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:1683-1693] — same body.
```

### Progress JSON shape created at run start

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3552-3563]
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
```

### Checkpoint write inside the transaction (post path; video has no lease branch)

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3393-3396]
            $lockedPost->forceFill([
                'publish_progress' => $progress,
                'publish_claimed_at' => $leaseId === null ? $lockedPost->publish_claimed_at : now(),
            ])->save();

// [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:1801]
            $lockedVideo->update(['publish_progress' => $progress]);
```

### Run-token check

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3521-3534]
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

### Publish-state enums (both models)

```php
// [VERIFIED: app/Models/Post.php:65-71]
    public const PUBLISH_STATES = [
        'idle',
        'queued',
        'running',
        'succeeded',
        'failed',
    ];

// [VERIFIED: app/Models/Video.php:62-68] — identical values.
```
Video has **no** `publish_claimed_at`/`publish_lease_id` property or cast: its property list includes `@property array<string, mixed>|null $publish_progress` [VERIFIED: app/Models/Video.php:38] and its casts include `'publish_progress' => 'array'` [VERIFIED: app/Models/Video.php:108].

### Constructor defaults that must keep working

```php
// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:31-38]
    public function __construct(
        private readonly PostPublishPlanner $planner,
        private readonly PublishEventRecorder $recorder = new PublishEventRecorder,
    ) {}

// [VERIFIED: app/Actions/Postsyncer/PublishVideoAction.php:25-32] — same shape with VideoPublishPlanner.

// [VERIFIED: tests/Unit/Actions/Postsyncer/PublishPostActionTest.php:88]
        $this->action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
```

### Recorder ordering contract (D-07, carried forward)

```php
// [VERIFIED: app/Support/Observability/PublishEventRecorder.php:18-25]
 * D-07 ordering contract:
 *  - The log line ALWAYS fires first, before the DB write, so the forensic
 *    trail survives any database failure or publish-transaction rollback.
 *  - The DB row is written best-effort. Callers must invoke record() only
 *    AFTER their DB::transaction closures have returned (never inside one);
```

### Client construction sites the contracts must replace

```php
// [VERIFIED: app/Actions/Socialreins/PublishToSocialreinsAction.php:454-460]
        $client = new SocialreinsClient(
            SocialreinsConfig::fromWorkspace($row->workspace),
            $row->language,
            $this->recorder,
            $row->workspace_id,
        );

// [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:121] (representative; six post sites)
            $client = new PostsyncerClient(
```

### Provider binding precedent — do not copy for workers

```php
// [VERIFIED: app/Providers/AppServiceProvider.php:47-52]
        $this->app->bind(PexelsProvider::class, function ($app): PexelsProvider {
            $workspace = $app->make(CurrentWorkspace::class)->get();
            abort_if($workspace === null, 404, 'No current workspace.');

            return new HttpPexelsProvider(PexelsConfig::fromWorkspace($workspace));
        });
```

## State of the Art

| Old Approach | Current Approach | When Changed | Impact |
|--------------|------------------|--------------|--------|
| God-class `PublishPostAction` (4,184 lines) / `PublishVideoAction` (2,583) | Orchestrators over collaborators under `app/Support/Postsyncer/` | Project decision 2026-11-30 (D-01/D-13) | One fix lands once; behavior-preserving [CITED: .planning/codebase/CONCERNS.md:12-16] |
| Concrete client construction at 24 sites | Two narrow `app/Contracts` interfaces bound in provider, fakeable in tests | Project decision 2026-11-30 (D-09–D-12) | Tests fake the interface instead of HTTP [VERIFIED: CONTEXT.md lines 51-64] |
| Hand-mirrored post/video guards | One path-aware `PublishState` | Project decision 2026-11-30 (D-03/D-06) | Removes the parity drift class flagged by CONCERNS.md:157-161 |
| HTTP-fake-only publish tests | Golden characterization suite + interface-faked tests layered alongside | Project decision 2026-11-30 (D-17/D-19/D-20) | Permanent regression proof across extractions |
| `publish_progress` JSON as the checkpoint store | Same in Phase 2; normalization is Phase 3 PUB-01 | Deferred [VERIFIED: CONTEXT.md lines 18,93; REQUIREMENTS.md:29] | No migration in this phase |

**Deprecated/outdated:** none introduced or removed in this phase.

## Assumptions Log

| # | Claim | Section | Risk if Wrong |
|---|-------|---------|---------------|
| A1 | A factory-style contract seam can satisfy D-10 (bind in provider), D-11 (`forLanguage` on base client), the per-workspace config requirement, and the carried-forward direct `new PublishPostAction(...)` constraint simultaneously | Pattern 2 / Open Question 1 | If not, the planner must choose between breaking direct construction (updating all test call sites) or a config-accepting method on a bound prototype — decide before writing tasks |
| A2 | The exact set of "methods publish Actions call today" for each contract (D-12) is the public method list quoted in Pattern 2, narrowed further by actual call sites | Pattern 2 | Too-wide interface violates D-12; too-narrow interface breaks a second consumer later |
| A3 | Golden scenarios selected from existing test names cover the monolith's observable branch surface | Pattern 3 / D-17 | A behavior changes silently across an extraction; mitigate by generating coverage from the existing 65+37 HTTP-fake tests |
| A4 | Dedicated Postgres test DB is reachable locally; CLI tools `pg_isready`/`psql` are not on PATH, so connectivity was not probed this session | Environment Availability | If the DB is not reachable, no suite can be run locally — planner should add a pre-flight `./vendor/bin/pest --filter=...` check |
| A5 | Moving `canonicalJson`/`groupKey` into a collaborator preserves byte-identical hash output | Pitfall 8 | In-flight publishes fail closed; golden plan-drift tests catch it |
| A6 | The golden suite can be captured without any source change, purely by adding tests against current behavior | Pattern 3 / D-17 | If a needed assertion requires a new seam, the "PR 0 = tests only" sequencing must be adjusted |

## Open Questions (RESOLVED)

1. **What is the exact contract surface that reconciles per-workspace config with constructor injection and direct `new` construction?**
   - What we know: clients require per-workspace config at construction [VERIFIED: PostsyncerClient.php:39-49; SocialreinsClient.php:21-30]; Actions derive config from the publishable in `handle()` [VERIFIED: PublishPostAction.php:117]; the existing provider binding is request-scoped and aborts on workers [VERIFIED: AppServiceProvider.php:47-52]; direct test construction passes only the planner [VERIFIED: PublishPostActionTest.php:88].
   - What's unclear: whether D-10's "constructor-injected into the Actions" means a bound stateless factory whose method accepts config, or a bound configured client resolved per call.
   - Recommendation: decide the signature first (Pattern 2 proposal), then write the contracts PR; keep it inside D-10/D-11 discretion. `[ASSUMED]`
   - RESOLVED: Adopt Pattern 2 — two narrow, stateless factory-style contracts bound in `AppServiceProvider` with no `CurrentWorkspace` lookup, plus concrete constructor defaults on the publish Actions so `new PublishPostAction(new PostPublishPlanner(...))` keeps working. Exact method names are planner discretion within D-10/D-11: `forConfig(PostsyncerConfig $config, ...)` on `PostsyncerClientContract` and `forLanguage(SocialreinsConfig $config, string $language)` on `SocialreinsClientContract`, both returning the contract type. Config is derived from the publishable's workspace inside `handle()`.

2. **Does `PublishState` also own `planMetadata`/`canonicalJson`/`groupKey`, or do those stay with the planners until the plan-reconciliation extraction?**
   - What we know: both Actions contain identical `planMetadata` bodies [VERIFIED: excerpts above] and near-identical canonicalization helpers [VERIFIED: PublishPostAction.php:4051-4071; PublishVideoAction.php:2465-2496].
   - What's unclear: D-13 says "extract shared publish state first; media resolution and plan reconciliation follow," which implies plan helpers may land in a later PR.
   - Recommendation: move only guard/lease/checkpoint/run-token methods into `PublishState` in PR 2; leave `planMetadata`/`canonicalJson` with the planners until the plan-reconciliation PR, but ensure every hash comparison site is inventoried now (Pitfall 2). `[ASSUMED]`
   - RESOLVED: Move only the duplicate guard, lease/run-token checks, checkpoint RMW, and `assertPlanUnchanged` into `PublishState` in the state PR; leave `planMetadata`/`canonicalJson`/`groupKey` with the planners until the plan-reconciliation PR. Inventory every `$progress['plan_hash']` comparison site before the first extraction and keep the named fail-closed test green at every PR (Pitfall 2).

3. **How far does PR 3+ decomposition go — separate media-resolution and plan-reconciliation collaborators, or one combined collaborator?**
   - What we know: D-13 names both, and existing `MediaUrlResolver` already exists as a collaborator [VERIFIED: file exists]; `LegacyPublishProgress` exists for legacy repair [VERIFIED: LegacyPublishProgress.php:5-50].
   - What's unclear: whether the plan-reconciliation collaborator subsumes the `reconcile*` public methods or only their hash checks.
   - Recommendation: one collaborator per responsibility (media resolution, plan reconciliation), preserving the public `reconcile*` entry points on the Actions. `[ASSUMED]`
   - RESOLVED: One collaborator per responsibility — `PlanReconciler` owns plan hashing plus drift/create/media-absent reconciliation, and a media-resolution collaborator relocates existing `MediaUrlResolver` call sites behind the orchestrator rather than reimplementing them. The Actions keep their public `reconcile*` entry points unchanged.

4. **Should the existing `Http::fake` suites be migrated to interface fakes in this phase, or only supplemented?**
   - What we know: 102 `Http::fake` occurrences in two suites [VERIFIED: this session]; D-19 says "add interface-faked tests alongside" and "migrate incrementally."
   - What's unclear: how many of the 102 to migrate before the phase is considered complete.
   - Recommendation: migrate only the suites touched by each extraction; leave the rest green and faked at HTTP until a later phase. `[ASSUMED]`
   - RESOLVED: Supplement only. Add interface-faked tests for each extraction's touched publish suite (post, video, SocialReins) and leave the remaining `Http::fake` sites green and unchanged; a big-bang rewrite is out of scope for Phase 2 (D-19, Pitfall 6).

## Environment Availability

| Dependency | Required By | Available | Version | Fallback |
|------------|------------|-----------|---------|----------|
| PHP | All app code, Pest, Larastan | ✓ | 8.5.11 CLI (project requires ^8.3) | — |
| Composer | Autoload / vendor binaries | ✓ | 2.11.2 | — |
| Node.js | Frontend gates (not used by this phase) | ✓ | 24.21.0 | — |
| Pest binary | All suites (`vendor/bin/pest`) | ✓ | installed in `vendor/` | — |
| phpunit.xml / tests/Pest.php | Test bootstrap | ✓ | present | — |
| PostgreSQL test DB | Real DB for `lockForUpdate`, JSONB, migrations | assumed | — | `docs/getting-started/local.md` setup; **not probed** — `pg_isready`/`psql` CLI missing on PATH (A4) |
| External docs providers | Documentation lookup | ✗ (brave/exa/firecrawl disabled in init context) | — | Codebase source-of-truth files read directly this session |

**Missing dependencies with no fallback:** none confirmed — the test DB may be reachable via PHP even without CLI tools, but this was not verified (A4).
**Missing dependencies with fallback:** none.

## Validation Architecture

> Included because `workflow.nyquist_validation` is **absent** from `.planning/config.json` (which contains only `workflow._auto_chain_active` and `git.allow_default_branch_commits`) [VERIFIED: .planning/config.json, read this session].

### Test Framework

| Property | Value |
|----------|-------|
| Framework | Pest ^5.1 + pest-plugin-laravel [VERIFIED: .planning/codebase/STACK.md:40-42] |
| Config file | `phpunit.xml`; bootstrap `tests/Pest.php` (RefreshDatabase opted in per class) [VERIFIED: .planning/codebase/TESTING.md:11-14] |
| Quick run command | `./vendor/bin/pest --filter=PublishPostAction --filter=PublishVideoAction` (adjust to a single class for <30s) `[ASSUMED]` |
| Full suite command | `./vendor/bin/pest` (serial, dedicated Postgres) [VERIFIED: CLAUDE.md:65-74] |
| Gates | `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --memory-limit=1G` [VERIFIED: CLAUDE.md:68-70] |

### Phase Requirements → Test Map

| Req ID | Behavior | Test Type | Automated Command | File Exists? |
|--------|----------|-----------|-------------------|-------------|
| ARCH-01 | Each extraction keeps observable post/video publish behavior identical | unit (golden) | `./vendor/bin/pest --filter=PublishPathGoldenTest` | ❌ Wave 0 — `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` |
| ARCH-02 | Fix to guard/checkpoint lives once and applies to both paths | unit | `./vendor/bin/pest --filter=PublishStateTest` | ❌ Wave 0 — `tests/Unit/Support/Postsyncer/PublishStateTest.php` |
| ARCH-03 | Clients injected via contracts; tests fake interface | unit + feature | `./vendor/bin/pest --filter=PublishPostActionContractFakeTest` | ❌ Wave 0 — interface-faked tests (D-19) |
| ARCH-04 | Duplicate-delivery guard and fail-closed plan-hash check hold | unit (named invariants) | `./vendor/bin/pest --filter=PublishInvariantsTest` | ❌ Wave 0 — dedicated named tests; existing guard test at `PublishPostActionTest.php:641` [VERIFIED] |

### Sampling Rate

- **Per task commit:** `./vendor/bin/pest --filter=<touched suite>` + `./vendor/bin/pint --test` (quick) `[ASSUMED]`
- **Per wave merge / PR:** `./vendor/bin/pest` + `./vendor/bin/pint --test` + `./vendor/bin/phpstan analyse --memory-limit=1G` [VERIFIED: CLAUDE.md:65-71]
- **Phase gate:** full suite green before `/gsd-verify-work`; Harun's in-chat go before each publish-path PR merge [VERIFIED: CLAUDE.md:98-113]

### Wave 0 Gaps

- [ ] `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` — characterization baseline for both paths (D-17/D-20)
- [ ] `tests/Unit/Support/Postsyncer/PublishStateTest.php` — shared state, post + video shapes (D-01/D-06)
- [ ] `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` — named guard + fail-closed hash tests (D-18)
- [ ] Interface-faked tests for `PostsyncerClientContract` / `SocialreinsClientContract` (D-19)
- [ ] Pre-flight check that the dedicated Postgres test DB is reachable (A4)
- [ ] No framework install needed — Pest/Pint/PHPStan already present [VERIFIED: `vendor/bin/pest` exists this session]

## Security Domain

> Included because `security_enforcement` is absent from config (enabled by default).

### Applicable ASVS Categories

| ASVS Category | Applies | Standard Control |
|---------------|---------|------------------|
| V2 Authentication | no | Publish path runs on queue workers; no new auth surface [VERIFIED: ARCHITECTURE.md:118-122] |
| V3 Session Management | no | No session context on workers [VERIFIED: .planning/codebase/TESTING.md:23] |
| V4 Access Control | **yes** | Workspace tenancy — progress/config must come from the publishable's workspace, never a request singleton [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:115-117; AppServiceProvider.php:47-52 pitfall] |
| V5 Input Validation | **yes** | `publish_progress` JSON shape checks (`assertProgressShape`) and plan-hash comparisons must survive extraction [VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3746-3843] |
| V6 Cryptography | **yes** | `hash_equals` on run tokens [VERIFIED: PublishPostAction.php:3530-3534]; per-workspace encrypted credentials unchanged [VERIFIED: INTEGRATIONS.md:15-24] |
| V7 Logging & Error Handling | **yes** | Recorder payloads carry ids/statuses only; no config/token dumps [VERIFIED: PublishEventRecorder.php:41-65; CONCERNS.md:60-64] |

### Known Threat Patterns for Laravel publish path

| Pattern | STRIDE | Standard Mitigation |
|---------|--------|---------------------|
| Cross-workspace publish via missing scope | Tampering / Information disclosure | Derive config from publishable's `workspace`, not `CurrentWorkspace` on workers; keep workspace id on events [VERIFIED: PublishEventRecorder.php:57-62] |
| Secrets leaking into logs/Sentry during refactor | Information disclosure | Contracts carry no credentials; recorder DTOs carry ids only; ADR-0002 split stays [VERIFIED: CONCERNS.md:60-64] |
| TOCTOU on progress row between token check and checkpoint write | Tampering | Keep `DB::transaction` + `lockForUpdate()` inside `PublishState` [VERIFIED: PublishPostAction.php:3370-3399] |
| Duplicate external delivery after finalization | Tampering | Preserve the verbatim `publish_state === 'succeeded'` + public-group guard (ARCH-04) [VERIFIED: quotes above] |
| Replay of a stale plan after content drift | Tampering | Preserve hash/group equality check and `hash()` canonicalization verbatim (ARCH-04) [VERIFIED: quotes above] |

## Sources

### Primary (HIGH confidence — files opened with Read this session, line ranges quoted above)

- `app/Actions/Postsyncer/PublishPostAction.php` — constructors, `handle()`, guards, transactions, plan hash, progress shape, canonicalization
- `app/Actions/Postsyncer/PublishVideoAction.php` — same surface, plus `startRun()` and no-lease behavior
- `app/Models/Post.php`, `app/Models/Video.php` — publish-state enums and lease-column asymmetry
- `app/Support/Observability/PublishEventRecorder.php` — D-07 ordering contract and emissions
- `app/Support/Postsyncer/PostsyncerClient.php`, `app/Support/Socialreins/SocialreinsClient.php` — contract method surfaces and constructors
- `app/Providers/AppServiceProvider.php` — binding precedent and worker hazard
- `app/Actions/Socialreins/PublishToSocialreinsAction.php` — per-language client construction sites
- `app/Support/Postsyncer/LegacyPublishProgress.php` — existing repair helper
- `.planning/phases/02-publish-path-decomposition/02-CONTEXT.md` — all locked decisions (user constraints, verbatim above)
- `.planning/REQUIREMENTS.md`, `.planning/ROADMAP.md`, `.planning/STATE.md` — requirements, success criteria, carried-forward concerns
- `CLAUDE.md`, `.planning/config.json` — engineering gates, Harun review gate, validation toggle
- `.planning/codebase/{CONCERNS,ARCHITECTURE,INTEGRATIONS,STACK,TESTING}.md` — audits that produced ARCH-01..04

### Secondary (MEDIUM confidence)

- `.planning/phases/01-publish-observability-monitoring/01-RESEARCH.md` and `01-PATTERNS.md` — Phase 1 seam details, video lease conclusion, instrumentation call sites [CITED]
- `docs/guides/postsyncer.md`, `docs/superpowers/specs/2026-08-25-postsyncer-in-cm-design.md` — operator reconciliation procedures and non-locked historical constraints [CITED]

### Tertiary (LOW confidence / `[ASSUMED]`)

- Design proposals in Pattern 2, Open Questions, and Wave 0 test-file names — planner discretion within D-01–D-20.

**Note:** External documentation providers (brave/exa/firecrawl) were disabled in the init context, so no external docs were fetched this session; all framework-behavior claims are either in-repo verified or marked `[ASSUMED]`.

## Metadata

**Confidence breakdown:**
- Standard stack: HIGH — existing stack verified in-repo and locally probed; no new packages
- Architecture: HIGH — extraction surface, guards, and model asymmetry read from source-of-truth files this session; MEDIUM for the contract-seam proposal (planner discretion)
- Pitfalls: HIGH — each grounded in a quoted source location or locked decision
- Assumptions: LOW by design — six items needing planner/user confirmation before execution

**Research date:** 2026-11-30
**Valid until:** 2026-12-30 (30 days; codebase-specific, stable; re-verify if Phase 1 instrumentation or the two Actions change materially)
