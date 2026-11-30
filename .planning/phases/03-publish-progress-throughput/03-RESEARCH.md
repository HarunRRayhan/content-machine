# Phase 3: Publish Progress & Throughput - Research

**Researched:** 2026-11-30
**Domain:** Laravel 13 queue publish path — normalized checkpoint storage, bounded provider waits, rate-limit fairness, per-group fan-out with concurrency-safe duplicate guards
**Confidence:** HIGH for in-repo source facts (files read this session); MEDIUM for Laravel/PostgreSQL behavior cited from official docs; LOW items are explicitly listed in the Assumptions Log

## <user_constraints>

## User Constraints (from CONTEXT.md)

### Locked Decisions

(copied verbatim from `.planning/phases/03-publish-progress-throughput/03-CONTEXT.md` `<decisions>`)

#### Progress table (PUB-01)
- **D-01:** Use ONE polymorphic `publish_groups` table for posts and videos, mirroring
  `socialreins_groups` (subject_type/subject_id + group slot + sequence) — not separate post/video
  tables and not per-provider tables. — **Reversibility:** costly — undoing it means splitting the
  table into per-type schemas and rewriting both publish paths' checkpoint reads, reintroducing the
  hand-mirrored logic Phase 2 just removed.
- **D-02:** Dual-write the new table and the existing `publish_progress` JSON column during Phase 3;
  drop the JSON column in a follow-up once every reader (jobs, `PlanReconciler`, `SocialreinsConfig`,
  the duplicate guard) has migrated.
- **D-03:** One row per publish group, covering BOTH PostSyncer and SocialReins from the start — not
  per platform target, and not PostSyncer-only. SocialReins reuses/extends its existing group state.
  — **Reversibility:** costly — reverting leaves two independent stores for in-flight state.
- **D-04:** Publishes already queued/running at deploy finish on the legacy JSON path; only new runs
  use the table. No backfill, no requeue of in-flight work — a mid-flight rewrite risks duplicate
  deliveries.
- **D-05:** A missing, partial, or corrupt progress row fails closed: stop the run, leave
  `publish_state` untouched, log and record a publish event, and leave resolution to the operator's
  reconcile command. No self-heal from the JSON mirror, no group reset-and-retry.
- **D-06:** Extend Phase 2's `PublishState` as the single owner of table rows AND the JSON mirror.
  No new `PublishProgress` collaborator, no Eloquent-model-plus-repository layer. —
  **Reversibility:** costly — splitting ownership creates two checkpoint writers with sequencing
  that must be hand-kept in sync.
- **D-07:** Identify a group row by a stable slot + sequence per subject (as `socialreins_groups`
  does); store the payload hash separately for drift detection so re-plans that refresh signed media
  URLs do not change row identity. — **Reversibility:** costly — changing identity invalidates
  existing row keys and weakens the duplicate-delivery guard.

#### Provider waits (PUB-02)
- **D-08:** PostSyncer uses short bounded polls with job re-release and an attempt counter — no new
  provider webhook integration (ADR-0001's webhook decision is Telegram-only; PostSyncer webhook
  support is unverified).
- **D-09:** SocialReins stays webhook-first through the existing signed `ApplySocialreinsWebhookAction`
  and `SocialreinsGroup` state machine, with a bounded poll as fallback for missed webhooks. Not
  uniform polling, not webhook-only.
- **D-10:** A waiting publish resumes by re-releasing the SAME job with a delay and an attempt counter
  in the payload; it re-enters `PublishState` at the waiting group. No dedicated wait/resume job, no
  fixed Laravel backoff array.
- **D-11:** On reaching the poll/retry cap with no provider answer, mark the publish uncertain, leave
  `publish_state` untouched, record the outcome, and route to the operator's reconcile command. No
  automatic reconciliation call, no outright failure flip.

#### Rate-limit fairness (PUB-03)
- **D-12:** Use separate rate-limit buckets per job class — publish vs scheduled sync — with a
  reserved share for publishes, so a sync burst can never consume the publish allowance. Not
  publish-priority gating, not time-sliced windows.
- **D-13:** The buckets live INSIDE `PostsyncerClient`/`SocialreinsClient` behind the existing Phase 2
  contracts. No new `ProviderRateLimiter` seam, no Action changes, no Laravel named-limiter service.
- **D-14:** A publish 429 re-releases the job with the provider's `Retry-After` delay; no worker
  blocked sleeping in the client.
- **D-15:** Buckets are global per provider (one publish bucket + one sync bucket for each of
  PostSyncer and SocialReins), not per workspace or per language token — matching the single-operator
  model and the provider's actual quota.

#### Group fan-out (PUB-04)
- **D-16:** A parent orchestrator enqueues ONE child job per publish group, each with its own lease
  and checkpoint row; the parent aggregates when all groups settle. Not fully independent jobs, and
  not serial groups. — **Reversibility:** costly — reverting rewrites job orchestration and the
  concurrency test suite.
- **D-17:** The parent aggregator is the sole writer of the final `publish_state` transition. No
  last-child atomic counter, no DB trigger or model observer (those hide business logic outside the
  Action pattern).
- **D-18:** Preserve all-or-nothing: if any fanned-out group fails, the item does NOT flip to
  `succeeded`, there is no new `partial` state, and successful groups remain visible in the new
  table. — **Reversibility:** one-way — a `partial` state would break the public success contract and
  redefine the OBS-03 success-rate metric.
- **D-19:** Prove the duplicate-delivery guard under concurrency with Pest tests running sibling
  group jobs against the dedicated PostgreSQL test DB (unique constraints + row locks), asserting
  only one public group is created. The Phase 2 golden suite stays unchanged. Interface-faked unit
  tests alone are not sufficient for concurrency behavior.
- **D-20:** Each group row carries its own lease token + run token; the parent's lease covers only
  aggregation. — **Reversibility:** costly — dropping per-group leases removes stuck-child
  detection and re-couples sibling retries.

#### Carried forward (not re-decided)
- Phase 1: the `PublishEventRecorder` seam and the job-id / content-id / operation-token correlation
  through-line survive every change; the provider HTTP events stay first-class.
- Phase 2: `PublishState` is the shared publish-state boundary; `PlanReconciler` is the sole owner of
  the fail-closed plan-hash check; both provider clients are injected via `app/Contracts` interfaces;
  golden characterization tests are permanent; direct `new PublishPostAction(...)` /
  `new PublishVideoAction(...)` call sites must keep working.
- Project constraints (PROJECT.md / CLAUDE.md): public success is all-or-nothing per operation;
  pipeline status flips only on full job success; `publish_progress` stays private; retries resume
  checkpoints; uncertain outcomes go to operator reconciliation; publish jobs run on the dedicated
  postsyncer connection/queue (900s timeout / 960s visibility) and only call Actions; every query is
  workspace-scoped; every publish-path PR waits for Harun's explicit in-chat go before merge.
- Ordering: PUB-04 fan-out follows PUB-01 normalization — early concurrency caused the #278–#286
  duplication bugs.
- The `docs/superpowers/specs/2026-08-25-postsyncer-in-cm-design.md` "Decisions (locked)" table is
  **non-locked** — a historical snapshot, constraints only.

### the agent's Discretion

(copied verbatim from `.planning/phases/03-publish-progress-throughput/03-CONTEXT.md`)

- Exact table name, column set, index choices, and payload JSON shape — provided stable slot +
  sequence identity and a separate payload hash are preserved (D-01, D-07).
- Concrete poll interval, attempt cap, and `Retry-After` padding within the 900s job timeout / 960s
  visibility window (D-08, D-10, D-11).
- Bucket sizes, reserve ratio, and the in-client bucket implementation (D-12–D-15).
- Child-job payload shape and how the parent detects all children settling, as long as the parent is
  the sole final-state writer (D-16, D-17).
- Exact concurrent-test scenarios, provided both the duplicate-delivery guard and the normalized
  progress invariants are exercised (D-19).

### Deferred Ideas (OUT OF SCOPE)

(copied verbatim from `.planning/phases/03-publish-progress-throughput/03-CONTEXT.md` `<deferred>`)

None raised as new capabilities during discussion. The following are explicitly deferred boundaries, not Phase 3 work:

- **Drop the `publish_progress` JSON column** — follow-up after Phase 3 once every reader has migrated to `publish_groups` (D-02).
- **PostSyncer webhook completion** — possible later if provider webhook support is confirmed; ADR-0001 is Telegram-only (D-08).
- **PostSyncer↔SocialReins routing rules** — Phase 4 (SAFE-01/02).
- **Flipping the default `publish_driver`** — project-level operational decision for Harun, out of scope milestone-wide.

</user_constraints>

<phase_requirements>
## Phase Requirements

| ID | Description | Research Support |
|----|-------------|------------------|
| PUB-01 | Per-group publish progress lives in a normalized table (posts and videos) replacing the `publish_progress` JSON column; in-flight publishes are queryable at group granularity and corrupt rows cannot silently change behavior | `publish_groups` polymorphic table + dual-write in `PublishState`, fail-closed validation (D-01–D-07); precedent `socialreins_groups` migration and `PublishState::assertProgressShape` |
| PUB-02 | A publish job no longer holds a queue worker for minutes on a single provider wait: bounded polls with job re-release (provider webhook where supported) replace the 300s blocking GET | `->timeout(300)` in `PostsyncerClient::send()`, 120s 429-wait budget, job release + attempt payload (D-08–D-11); Laravel `release()` docs |
| PUB-03 | Scheduled status-sync cannot starve queued publishes of the provider rate-limit budget (separate buckets or publish-priority) | `SyncScheduledPostsAction::forConfig(..., 0)` vs publish's 120s budget; in-client publish/sync buckets with reserved publish share (D-12–D-15) |
| PUB-04 | Multi-group posts fan out per group without duplicate deliveries, built on the normalized checkpoint model | Parent orchestrator + per-group child jobs, parent-only final transition, real-PostgreSQL concurrency tests (D-16–D-20); existing duplicate guard `publish_state === 'succeeded' && hasExistingPublicGroup` |
</phase_requirements>

## Project Constraints (from CLAUDE.md)

No `AGENTS.md` exists at the repo root; `./CLAUDE.md` is the authoritative project instruction file and is treated with the same force as locked decisions. All directives below are `[VERIFIED: CLAUDE.md]`.

1. **Action pattern:** every write operation in an `Action` class under `app/Actions/{Domain}/{Verb}{Noun}Action.php`, one public `handle()`, constructor-injected, no `lorisleiva/laravel-actions`. Controllers thin; models thin (relationships/casts/scopes/accessors only). Business logic in a model means it belongs in an Action.
2. **DTOs:** plain PHP `readonly` classes under `app/Data/{Domain}/`, named constructors (`::fromRequest`, `::fromArray`), no setters, no `spatie/laravel-data` unless concretely needed. Never pass raw `$request->all()` or untyped arrays into an Action.
3. **SOLID:** open/closed via new classes implementing interfaces, Liskov-swappable implementations, small interfaces, dependency inversion through `app/Contracts/` bound in `app/Providers/` and injected into Actions.
4. **DRY:** grep for an existing helper before writing a new one; shared logic in `app/Concerns/`, a small service, or a scope; config-shaped repetition in `config/*.php`.
5. **Testing:** Pest in `tests/`; every Action, DTO boundary constructor, policy/gate and non-trivial trait gets a test. Before commit `./vendor/bin/pest`, `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 7) must pass. Dedicated PostgreSQL test DB; Pest serial (parallel workers race migrations).
6. **Layout:** integrations behind `app/Contracts/`; thin orchestrators; additive-only migrations; `routes/web.php` public, `routes/dashboard.php` auth+verified+workspace, `routes/settings.php` settings; listeners auto-discovered (do not also register by hand); operational secrets in `.secrets/<service>.env`, never in app `.env`.
7. **Shipping:** open a PR when locally green; wait for CI; self-review; **paste the PR URL in Harun's chat and wait for his explicit go before squash-merge when the change touches PostSyncer publish, media resolution, queues, or anything that can put wrong content live**. Every plan in this phase is on the publish path, so this gate applies to all of them.
8. Process constraint from CONTEXT.md: no em dashes in user-facing copy `[VERIFIED: 03-CONTEXT.md:211-214]`.

## Summary

Phase 3 changes the mechanics of the existing publish pipeline without changing its public outcomes. The shared checkpoint owner is `PublishState` (`app/Support/Postsyncer/PublishState.php`), a concrete path-aware class that already holds the duplicate-delivery guard, lease/run-token checks and the single locked read-modify-write of `publish_progress`; the plan-hash check was moved to `PlanReconciler` in Phase 2 and must stay there `[VERIFIED: app/Support/Postsyncer/PublishState.php:18-36,70-177; app/Support/Postsyncer/PlanReconciler.php:9-27]`. The normalized-table precedent already exists: `socialreins_groups` is a polymorphic per-subject, per-language, sequenced table with a unique idempotency key, a state column and `expected_targets` `[VERIFIED: database/migrations/2026_11_07_000001_create_socialreins_groups_table.php:11-39]`.

The three throughput problems are all present and located. The long worker hold is `->timeout(300)` applied to every provider request in `PostsyncerClient::send()` plus `Http::timeout(300)` in `downloadMedia()`, together with a 120-second cumulative 429 sleep budget (`PUBLISH_RATE_LIMIT_WAIT_SECONDS = 120`) `[VERIFIED: app/Support/Postsyncer/PostsyncerClient.php:24-32,337-345,561-598,622-628]`. Rate-limit fairness is currently only an informal arrangement: the sync action derives a client with **zero** wait (`forConfig($config, 0)`) and caps itself at 20 requests per run with a floor of 30, while publishes derive a client with the 120-second budget; both still draw on the same provider-side quota `[VERIFIED: app/Actions/Postsyncer/SyncScheduledPostsAction.php:36-45,80-120; app/Actions/Postsyncer/PublishPostAction.php:141-150]`. Fan-out is serial today: `foreach ($groups as $index => $group)` in both orchestrators, checkpointing after every external create `[VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:179-346; app/Actions/Postsyncer/PublishVideoAction.php:148-]`.

Because every one of these files is on the publish path, every plan carries the Harun in-chat merge gate, the golden `PublishPathGoldenTest` and `PublishInvariantsTest` must pass unchanged, and direct `new PublishPostAction(...)` / `new PublishVideoAction(...)` construction must keep working `[VERIFIED: 03-CONTEXT.md:99-115; tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php:19-45; tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php:19-40]`.

**Primary recommendation:** land PUB-01 first as a single locked `PublishState` dual-write onto one polymorphic `publish_groups` table (no backfill, fail closed on bad rows), then layer bounded polls/job re-release and in-client publish/sync buckets, and only then introduce per-group child jobs with a parent-only final transition proven by real-PostgreSQL concurrency tests.

## Architectural Responsibility Map

| Capability | Primary Tier | Secondary Tier | Rationale |
|------------|-------------|----------------|-----------|
| Normalized per-group checkpoint rows + JSON mirror | Database / Storage | API / Backend (`PublishState`) | Schema-level uniqueness + row locks are the only way to make the duplicate guard hold under concurrent sibling jobs; `PublishState` is the sole writer (D-06) |
| Fail-closed validation of a missing/partial/corrupt row | API / Backend (`PublishState` + `PlanReconciler`) | Database / Storage | Validation is business logic, belongs in the Action-support layer, not a DB trigger or model observer (D-05, D-17) |
| Bounded provider waits and job re-release | API / Backend (provider clients + queue jobs) | Database / Storage (checkpoint row) | The worker must not sleep; the client makes short calls, the job carries delay + attempt, and `PublishState` re-enters at the waiting group (D-08, D-10, D-14) |
| Publish vs sync rate-limit buckets | API / Backend (inside the two provider clients) | — | D-13 forbids a new service seam or Laravel named limiter; D-15 makes the buckets global per provider |
| SocialReins webhook-first settlement | API / Backend (`ApplySocialreinsWebhookAction`, `SocialreinsGroup`) | Database / Storage | Signed webhook is authoritative; `ReconcileSocialreinsGroupsAction` is the bounded poll fallback (D-09) |
| Multi-group fan-out + final-state aggregation | API / Backend (parent orchestrator Action) | API / Backend (per-group child jobs) | The parent alone writes the final `publish_state`; children own only their group row and lease (D-16, D-17, D-20) |
| Publish-event correlation (claim/checkpoint/retry/finalize/provider_http) | API / Backend (`PublishEventRecorder`) | Database / Storage (`publish_events`) | One seam, ids only, emitted after transactions return (Phase 1 carried forward) |
| Workspace scoping of every new query | Database / Storage | API / Backend | `BelongsToWorkspace` + explicit `workspace_id` on the new shared table; SAFE-03 will enforce this globally in Phase 4 |

## Standard Stack

The phase adds **no new external packages**. Everything needed already ships with the project: Laravel's database queue, `lockForUpdate()`, `ShouldBeUnique`, `WithoutOverlapping`, `Http` client, and Pest with a real PostgreSQL test database. The Package Legitimacy Gate is therefore not applicable (see Package Legitimacy Audit).

### Core

| Library | Version | Purpose | Why Standard |
|---------|---------|---------|--------------|
| PHP | `^8.3` declared; 8.5.11 installed | Language/runtime | `readonly` DTOs and promoted properties are already the project convention `[VERIFIED: composer.json; php --version this session]` |
| `laravel/framework` | `^13.17` declared; **v13.40.0** installed | Queues, DB transactions, HTTP client, migrations | Already the backbone; Laravel's `release()`, `retry_after`, unique jobs and `WithoutOverlapping` supply the re-release mechanism `[VERIFIED: composer.json; vendor/composer/installed.json; CITED: https://laravel.com/docs/13.x/queues#releasing-jobs]` |
| PostgreSQL | 17 (CI and local Docker `gsd-testing-pg`) | Test DB + production DB | Golden and concurrency tests rely on JSONB, partial indexes, CHECK constraints and `lockForUpdate` that SQLite ignores `[VERIFIED: phpunit.xml comment; docs/getting-started/local.md:95-126; docker ps this session]` |
| Pest | **5.3.5** installed | Test framework | Project standard; serial run against dedicated PostgreSQL DB `[VERIFIED: vendor/bin/pest --version; CLAUDE.md]` |
| Larastan / PHPStan | level 7 | Static analysis | Enforced by CI; `phpstan.neon` includes Larastan and Carbon extensions `[VERIFIED: phpstan.neon]` |

### Supporting

| Library / file | Version | Purpose | When to Use |
|----------------|---------|---------|-------------|
| `app/Support/Postsyncer/PublishState.php` | current | Sole checkpoint writer, duplicate guard, lease/run-token checks | Every table/JSON dual-write and fail-closed validation (D-05, D-06) |
| `app/Support/Postsyncer/PlanReconciler.php` | current | Sole fail-closed plan-hash owner; canonical `groupKey()`/`stableMediaUrl()` | Payload-hash separation from row identity (D-07) — reuse `stableMediaUrl`, do not re-implement URL normalization |
| `app/Support/Postsyncer/PostsyncerClient.php` | current | Provider HTTP + 429 backoff + rate-limit wait event | Bounded polls and in-client publish/sync buckets (D-08, D-13, D-14) |
| `app/Support/Socialreins/SocialreinsClient.php` + `SocialreinsResults.php` | current | Group create/retry, group read; monotonic snapshot/webhook merge | Webhook-first completion and late-snapshot protection (D-09) |
| `app/Support/Observability/PublishEventRecorder.php` | current | One seam for log + `publish_events` + Sentry context | Fail-closed events (D-05) and cap-reached/uncertain events (D-11) |
| `app/Jobs/PublishPostJob.php`, `PublishVideoJob.php`, `PublishSocialreinsJob.php` | current | Queue discipline, `WithoutOverlapping`, unique-id, run-token re-entry | Re-release mechanics and per-group child jobs (D-10, D-16, D-20) |

### Alternatives Considered

| Instead of | Could Use | Tradeoff |
|------------|-----------|----------|
| In-client buckets (D-13, locked) | Laravel `RateLimiter` named limiters / `RateLimited` middleware | Rejected by D-13; need provider-specific `Retry-After` semantics and no new named-limiter service |
| Same-job re-release (D-10, locked) | Dedicated `WaitForPublishJob` + fixed `$backoff` array | Rejected by D-10; extra job class and re-entrancy would duplicate leases |
| One polymorphic table (D-01, locked) | Separate post/video or per-provider tables | Rejected by D-01/D-03; reintroduces hand-mirrored logic Phase 2 just removed |
| Webhook for PostSyncer (D-08) | New provider webhook integration | Rejected as unverified; ADR-0001 is Telegram-only `[VERIFIED: docs/adr/0001-webhook-not-polling.md:1-40]` |

**Installation:** none. Do not add packages in this phase.

**Version verification:** `composer.json` declares `laravel/framework ^13.17`, `php ^8.3`, `pestphp/pest` dev requirement; installed versions were read from `vendor/composer/installed.json` (Laravel v13.40.0, Pest 5.3.5) and `php --version` (PHP 8.5.11) this session `[VERIFIED]`. `npm`/Node (v24.21.0/npm 12.1.0) are present but untouched by this phase.

## Package Legitimacy Audit

**Not applicable — this phase installs no external packages.** The Standard Stack is entirely in-repo framework code already installed and verified above.

| Package | Registry | Age | Downloads | Source Repo | Verdict | Disposition |
|---------|----------|-----|-----------|-------------|---------|-------------|
| none | — | — | — | — | — | — |

**Packages removed due to SLOP verdict:** none
**Packages flagged as suspicious (SUS):** none
**Packages gated behind `checkpoint:human-verify`:** none (no new installs)

## Architecture Patterns

### System Architecture Diagram

```text
                    +---------------------------+
  enqueue (UI/API)  | EnqueuePostPublishAction  |   frozen plan hash + group keys
  ----------------> | EnqueueVideoPublishAction |   (freezePlan, Phase 2)
                    +-------------+-------------+
                                  |
                                  v
                    +---------------------------+
                    |  postsyncer queue (DB)    |   dedicated connection;
                    |  900s timeout / 960s vis. |   ShouldBeUnique + WithoutOverlapping
                    +-------------+-------------+
                                  |
                +-----------------+------------------+
                |                                    |
                v                                    v
   +------------------------+          +---------------------------+
   | Parent orchestrator    |          | Scheduled sync (cron 5m)  |
   | PublishPostAction /    |          | SyncScheduledPostsAction  |
   | PublishVideoAction     |          | sync bucket (0s wait)     |
   +-----------+------------+          +-------------+-------------+
               |                                     |
               |  one child job per group            | GET /posts
               v                                     v
   +------------------------+          +---------------------------+
   | Per-group child jobs   |          | POSTSYNCER / SOCIALREINS  |
   | own lease + run token  |          | provider quota (shared)   |
   +-----------+------------+          +-------------+-------------+
               |                                     ^
               |  bounded create/status call         | publish bucket (reserved share)
               v                                     |
   +------------------------+                        |
   | PublishState           |<-----------------------+
   | lockForUpdate; writes  |  429 Retry-After -> re-release SAME job with delay + attempt
   | publish_groups TABLE   |
   | + publish_progress JSON|
   +-----------+------------+
               |
               | fail closed on missing/partial/corrupt row
               v
   +------------------------+      webhook-first:  +------------------------------+
   | publish_events / log   |      ApplySocialreinsWebhookAction -> SocialreinsGroup
   | (recorder, after txn)  |      bounded reconcile fallback for missed webhook
   +------------------------+      +------------------------------+
               |
               v
   operator: postsyncer:reconcile-* / socialreins:reconcile   (uncertain outcomes)
```

### Recommended Project Structure

```text
app/
├── Actions/{Postsyncer,Socialreins}/   # thin orchestrators; parent fan-out + child-group entry points
├── Data/{Postsyncer,...}/              # readonly DTOs for child payloads / row boundaries
├── Jobs/                               # re-release mechanics; per-group child jobs (no new wait/resume job)
├── Models/PublishGroup.php             # optional thin Eloquent model for the new table (no repository layer)
├── Support/Postsyncer/PublishState.php # SOLE owner of table rows + JSON mirror
├── Support/Postsyncer/PlanReconciler.php # sole plan-hash owner; stableMediaUrl reused for payload hash
├── Support/Postsyncer/PostsyncerClient.php # in-client publish/sync buckets
├── Support/Socialreins/SocialreinsClient.php # in-client publish/sync buckets
database/migrations/                    # additive-only: create publish_groups (+ indexes)
tests/
├── Unit/Support/Postsyncer/            # PublishState table + fail-closed tests
├── Unit/Actions/Postsyncer/            # existing golden + invariant suites (UNCHANGED); wait/re-release
├── Unit/Actions/Postsyncer/            # new sync-bucket tests
└── Feature/Postsyncer/                 # real-PostgreSQL sibling-job concurrency tests
```

### Pattern 1: Polymorphic, sequenced checkpoint row with separate payload hash (D-01, D-07)

**What:** one row per publish group keyed by `(subject_type, subject_id, slot/sequence)`, with the payload hash in its own column so a re-plan that refreshes signed media URLs does not change row identity.

**When to use:** every checkpoint write on both publish paths, PostSyncer and SocialReins.

**Example (precedent, verbatim from the SocialReins migration):**

```php
// Source: database/migrations/2026_11_07_000001_create_socialreins_groups_table.php:11-39
$table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
$table->string('subject_type', 10);
$table->unsignedBigInteger('subject_id');
$table->string('language', 20);
$table->unsignedSmallInteger('sequence');
$table->string('idempotency_key')->unique();
$table->string('state', 20)->default('pending');
$table->text('request');
$table->uuid('group_id')->nullable()->unique();
$table->unsignedInteger('expected_targets')->nullable();
$table->unsignedSmallInteger('retry_attempt')->default(1);
$table->json('results')->nullable();
$table->text('error')->nullable();
$table->unique(['subject_type', 'subject_id', 'language', 'sequence'], 'socialreins_groups_sequence_unique');
```

`[VERIFIED: database/migrations/2026_11_07_000001_create_socialreins_groups_table.php:11-39]`. The exact new-table column set is explicitly at the planner's discretion (CONTEXT.md discretion) — do not treat the names above as locked for `publish_groups`. For payload hashing, reuse `PlanReconciler::stableMediaUrl()` and `canonicalJson()` verbatim rather than writing a second normalizer `[VERIFIED: app/Support/Postsyncer/PlanReconciler.php:154-240]`.

### Pattern 2: One locked read-modify-write, events after the transaction (D-05, D-06)

**What:** `PublishState::saveProgressForRun()` wraps the whole subject read, ownership checks and write in `DB::transaction` + `lockForUpdate()`; recorder calls happen only after it returns.

**When to use:** every table + JSON dual-write; extend this method, do not create a second writer.

**Example (current owner, verbatim shape):**

```php
// Source: app/Support/Postsyncer/PublishState.php:123-177
return DB::transaction(function () use ($subject, $progress, $runToken, $leaseId): bool {
    if ($subject instanceof Post) {
        $locked = Post::query()->whereKey($subject->getKey())->lockForUpdate()->first();
        // run-token, approval, lease and Telegram-request checks
        if ($locked === null /* ... */) { return false; }
        $locked->forceFill([
            'publish_progress' => $progress,
            'publish_claimed_at' => $leaseId === null ? $locked->publish_claimed_at : now(),
        ])->save();
        return true;
    }
    // Video branch writes only publish_progress (no lease columns)
});
```

`[VERIFIED: app/Support/Postsyncer/PublishState.php:114-177; app/Support/Observability/PublishEventRecorder.php:18-26]`. Row locking semantics are documented by PostgreSQL: "If `FOR UPDATE`, `FOR NO KEY UPDATE`, `FOR SHARE` or `FOR KEY SHARE` is specified, the `SELECT` statement locks the selected rows against concurrent updates" `[CITED: https://www.postgresql.org/docs/current/sql-select.html#SQL-FOR-UPDATE-SHARE]`.

### Pattern 3: Re-release the same job with delay + attempt counter (D-10, D-14)

**What:** instead of `Sleep::for($wait)->seconds()` inside the client, the publish side emits a retryable "wait" condition; the queue job re-releases itself with the provider's `Retry-After` delay and an incremented counter in its payload, then re-enters `PublishState` at the waiting group.

**When to use:** any PostSyncer wait that would otherwise block the worker; a publish 429.

**Example (Laravel-documented mechanics, not the final in-repo API):**

```php
// Source: https://laravel.com/docs/13.x/queues#releasing-jobs / #preventing-job-overlaps
// Returning the job to the queue with a delay keeps the SAME job and increments attempts.
return $this->release($delaySeconds);
```

`[CITED: https://laravel.com/docs/13.x/queues#releasing-jobs]`. Releasing an overlapping or rate-limited job increments the job's attempt count, so any fixed `$backoff` array must be reconciled with the explicit payload counter (D-10). The precise in-repo hand-off (which exception or event crosses Action → Job while preserving direct-constructor call sites) is an open question below. `[ASSUMED]` values: the concrete poll interval and cap are discretion, not facts.

### Pattern 4: Parent owns the final transition; children own their group row (D-16, D-17, D-20)

**What:** a parent orchestrator dispatches one child per planned group; each child mutates only its own `publish_groups` row under a row lock with its own lease/run token; the parent checks that all rows settled and is the only writer of the final `publish_state`.

**When to use:** PUB-04, after PUB-01 is stable (ordering constraint from CONTEXT.md).

**Verified anchors:** the existing duplicate guard is `publish_state === 'succeeded' && hasExistingPublicGroup()` `[VERIFIED: app/Support/Postsyncer/PublishState.php:65-91]`; the existing final transition is `finalizeSuccess()` called once after every group is complete `[VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:349-393]`; per-group checkpoints already sort by `index` and use `group_key` `[VERIFIED: app/Actions/Postsyncer/PublishState.php:539-553, app/Actions/Postsyncer/PublishPostAction.php:317-346]`.

### Anti-Patterns to Avoid

- **Second checkpoint writer:** adding a `PublishProgressRepository` or model-plus-service parallel to `PublishState` splits sequencing (D-06).
- **Self-heal from the JSON mirror:** D-05 forbids using `publish_progress` to repair a missing/corrupt table row — that would let a corrupt row silently change behavior.
- **Sleeping in the client:** `Sleep::for($wait)->seconds()` at `PostsyncerClient.php:595` is the exact pattern being replaced; D-14 forbids a worker blocked sleeping for 429s.
- **Fixed Laravel backoff array as the wait policy:** D-10 explicitly rejects it; current `public array $backoff = [10, 60, 300]` `[VERIFIED: app/Jobs/PublishPostJob.php:42-45]` must not become the poll schedule.
- **Partial success state:** D-18 is one-way — no `partial`, no final state flip from a child.
- **DB trigger / model observer for aggregation:** D-17 — hidden business logic violates the Action pattern.
- **Backfilling in-flight publishes:** D-04 — a mid-flight rewrite risks duplicate deliveries.
- **Faking only the interface for concurrency tests:** D-19 requires real PostgreSQL unique constraints + row locks.

## Don't Hand-Roll

| Problem | Don't Build | Use Instead | Why |
|---------|-------------|-------------|-----|
| Stable group identity across re-plans with signed URLs | A new URL-normalizing hash function | `PlanReconciler::stableMediaUrl()` + `canonicalJson()` / `groupKey()` | Byte-identical output is pinned by golden tests; a second normalizer will drift `[VERIFIED: app/Support/Postsyncer/PlanReconciler.php:154-286]` |
| Fail-closed progress validation | Ad-hoc `isset` chains | `PublishState::assertProgressShape()` + `assertCompletedGroupsBelongToPlan()` | Already encodes version/state/phase enums and the corrupt-data exception message `[VERIFIED: app/Support/Postsyncer/PublishState.php:214-303,631-661]` |
| Publish-event logging / Sentry context | Direct `Log::` or `PublishEvent::create()` | `PublishEventRecorder::record()` | One seam, log-first after transaction, swallow-on-failure; preserves job/content/token correlation `[VERIFIED: app/Support/Observability/PublishEventRecorder.php:11-66]` |
| Duplicate-delivery guard | New guard in a child job | `PublishState::alreadySucceeded()` / `hasExistingPublicGroup()` | One owner, shared post/video; golden and invariant tests pin it `[VERIFIED: app/Support/Postsyncer/PublishState.php:65-91]` |
| SocialReins settlement | New polling loop replacing webhooks | `ApplySocialreinsWebhookAction` + `ReconcileSocialreinsGroupsAction` + `SocialreinsResults` monotonic merge | Already handles signed events, `expected_targets`, late-snapshot precedence `[VERIFIED: app/Actions/Socialreins/ApplySocialreinsWebhookAction.php:8-68; app/Actions/Socialreins/ReconcileSocialreinsGroupsAction.php:11-86; app/Support/Socialreins/SocialreinsResults.php:18-25]` |
| Job dedupe / overlap prevention | Custom DB lock table | `ShouldBeUnique`, `uniqueId()`, `WithoutOverlapping(...)->shared()` | Already used by all three publish jobs with 900s/1020s windows `[VERIFIED: app/Jobs/PublishPostJob.php:23-103; CITED: https://laravel.com/docs/13.x/queues#unique-jobs]` |
| Rate-limit fairness | Laravel named limiter service / new `ProviderRateLimiter` class | In-client publish/sync buckets behind the existing contracts (D-13) | Locked decision; keeps Action sites and interface fakes unchanged |

**Key insight:** every problem in this phase has an existing owner. The work is extending those owners (rows in `PublishState`, buckets in the clients, re-release in the jobs, aggregation in the parent Action), not adding parallel machinery.

## Runtime State Inventory

This phase replaces the checkpoint storage mechanism and introduces a new queue fan-out, so the migration-phase inventory is included even though no rename occurs.

| Category | Items Found | Action Required |
|----------|-------------|------------------|
| Stored data | `posts.publish_progress` and `videos.publish_progress` JSONB columns; 32 files in `app/` reference `publish_progress`, heaviest `PublishPostAction.php` (41), `PublishVideoAction.php` (24), `MoveOffPostsyncerAction.php` (15), `PublishState.php` (14) `[VERIFIED: codebase grep this session]`. Model casts `publish_progress => array` on both `[VERIFIED: app/Models/Post.php:119-130; app/Models/Video.php:101-110]` | **Data migration:** additive `publish_groups` table + dual-write for NEW runs only (D-02/D-04). **No backfill** of existing JSON rows — in-flight publishes finish on the legacy path. Every reader listed in D-02 (`PublishState`, jobs, `PlanReconciler`, `SocialreinsConfig`, duplicate guard) must be reviewed; the JSON column stays until a follow-up. |
| Live service config | None — workspace provider settings live in `workspaces.settings` (`postsyncer`, `socialreins`, `publish_driver`) and are edited through Settings Actions, not a provider UI outside git `[VERIFIED: app/Support/Socialreins/SocialreinsConfig.php:253-258,375-437]` | No action. Bucket sizes are new code constants/config at planner discretion, not external service config. |
| OS-registered state | None. Scheduler registrations are in git (`routes/console.php`: `postsyncer:sync-scheduled` every 5 min, `socialreins:reconcile` every 5 min, `postsyncer:watchdog` every minute) `[VERIFIED: routes/console.php:18-56]` | Code edit only if a new reconcile cadence is needed; no OS re-registration. |
| Secrets/env vars | None. Provider credentials are encrypted per workspace in `settings` (`Crypt::encryptString`) and operational tokens live in `.secrets/`; the recorder's events carry ids/stages only, never tokens `[VERIFIED: app/Support/Socialreins/SocialreinsConfig.php:267-275,412-431; app/Support/Observability/PublishEventData.php:5-13]` | No key or env rename. Do not add infra tokens to `.env` or `config/*.php` defaults. |
| Build artifacts / installed packages | None. Installed versions verified from `vendor/composer/installed.json` (Laravel v13.40.0, Pest 5.3.5); no package installation in this phase | None. |
| Queue messages in flight (canonical question) | Jobs already serialized on the `postsyncer` queue carry `runToken`, `operationId`, `leaseId` and legacy JSON progress `[VERIFIED: app/Jobs/PublishPostJob.php:42-74; app/Jobs/PublishVideoJob.php:42-50]` | Per D-04, let them finish on the legacy path. Do not requeue or rewrite their payloads; new fan-out/child payloads must deserialize safely for old jobs (follow the existing "explicit defaults let old serialized jobs deserialize" pattern at `PublishPostJob.php:47-53`). |

## Common Pitfalls

### Pitfall 1: Chasing a stale line number from the 2026-11-21 audit
**What goes wrong:** `.planning/codebase/CONCERNS.md:74-78` says "`PostsyncerClient.php` line 311 uses `Http::timeout(300)` for a GET". The current file has no timeout at line 311 in that form.
**Why it happens:** the codebase map predates Phase 1/2 changes (pre-check warning in the task scope).
**How to avoid:** treat CONTEXT.md + source files as truth. The actual long waits are `->timeout(300)` on every request at `PostsyncerClient.php:622-628`, `Http::timeout(300)` at `:337-345`, and the 120s 429 budget at `:24-32,561-598` `[VERIFIED]`.
**Warning signs:** a plan that edits line 311 or assumes the timeout applies only to status GETs.

### Pitfall 2: Treating the 120s wait budget as shareable with sync
**What goes wrong:** the publish client already gets 120s of 429 waits while sync gets 0, yet both still consume the same 60-per-minute provider quota (documented in `docs/guides/postsyncer.md` and the sync action's header comment).
**Why it happens:** "no wait" is not the same as a reserved allowance; a sync burst can still spend the shared window.
**How to avoid:** implement D-12/D-15 buckets inside the clients with a reserved publish share; sync must not be able to consume it.
**Warning signs:** a plan that only changes `rateLimitWaitSeconds` values and calls PUB-03 done.

### Pitfall 3: Fan-out before normalization is stable
**What goes wrong:** sibling group jobs race, duplicated public groups appear (#278–#286).
**Why it happens:** checkpoint state lived in one JSON column with hand-mirrored logic and no per-group row locks.
**How to avoid:** keep the PUB-01 → PUB-04 ordering; each child gets its own row, lease and run token; unique index + `lockForUpdate()` under real PostgreSQL in tests (D-19/D-20).
**Warning signs:** a plan that introduces child jobs in the same task as the migration.

### Pitfall 4: Silent recovery from a corrupt row
**What goes wrong:** a partial/corrupt `publish_groups` row is repaired from the JSON mirror or reset-and-retried, changing publish behavior without an operator.
**Why it happens:** dual-write creates two plausible sources of truth.
**How to avoid:** fail closed — throw, leave `publish_state` untouched, emit a publish event, defer to reconcile (D-05). Mirror is write-only for legacy readers during Phase 3.
**Warning signs:** code that reads `publish_progress` when a table row is missing.

### Pitfall 5: Losing the direct-constructor call sites
**What goes wrong:** golden tests and operator code use `new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver))` with no container; a new constructor dependency breaks them.
**Why it happens:** new collaborators added as required constructor params.
**How to avoid:** keep concrete defaults for any new seam (Phase 1/2 precedent: `new PublishEventRecorder`, `new PostsyncerClientFactory`) `[VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:36-47; tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php:38-42]`.
**Warning signs:** a plan that changes the constructor signature without a default.

### Pitfall 6: Confusing provider-side idempotency with CM-side guards
**What goes wrong:** assuming PostSyncer dedupes creates by `Idempotency-Key`. The client sends `Idempotency-Key` on create/upload, but the operator guide states PostSyncer ignores create keys and there is no id to look up before a resend (`PostsyncerClient.php:569-572`, `docs/guides/postsyncer.md`).
**Why it happens:** API versions differ; the key is a CM-side replay token, not a provider guarantee.
**How to avoid:** keep the stable slot + sequence row identity and the `publish_state === 'succeeded'` guard as the authoritative duplicate guard (D-07); one create resend at most (`$resends = 1` for create) `[VERIFIED: app/Support/Postsyncer/PostsyncerClient.php:569-572]`.
**Warning signs:** a plan that removes the duplicate guard because "the provider dedupes".

### Pitfall 7: Losing correlation on new events
**What goes wrong:** fail-closed / cap-reached events omit `job_id`, `publishable_id`, `operation_id` or `run_token`, or are written inside a transaction and vanish on rollback.
**Why it happens:** new code paths bypass `PublishEventRecorder`.
**How to avoid:** go through the recorder with `PublishEventData` factories (`claim`, `checkpoint`, `retry`, `finalize`, `providerHttp`) and emit after the transaction returns `[VERIFIED: app/Data/Observability/PublishEventData.php:35-174; app/Support/Observability/PublishEventRecorder.php:18-26]`.
**Warning signs:** direct `Log::` calls or recorder calls inside `DB::transaction`.

### Pitfall 8: Fixed retry array colliding with payload attempt counter
**What goes wrong:** `tries = 3` with `backoff = [10, 60, 300]` plus an explicit payload attempt counter double-counts or exhausts before the poll cap.
**Why it happens:** re-release increments Laravel's attempt count `[CITED: https://laravel.com/docs/13.x/queues#preventing-job-overlaps]`.
**How to avoid:** define one authoritative counter (D-10's payload counter) and tune `tries`/`retryUntil` so the job is not killed by the framework before the application's cap is reached.
**Warning signs:** a plan that adds an attempt counter but leaves `tries = 3` unchanged.

### Pitfall 9: Letting a late SocialReins snapshot overwrite a newer webhook
**What goes wrong:** a bounded poll fallback writes an older group snapshot after a webhook already settled the group.
**Why it happens:** snapshot and webhook arrive out of order.
**How to avoid:** keep `SocialreinsResults::mergePost()`/`mergeTarget()` monotonic rank + `reset_at` precedence `[VERIFIED: app/Support/Socialreins/SocialreinsResults.php:18-25,239-324]`.
**Warning signs:** a fallback poll that assigns results directly instead of using `mutateResults()`.

## Code Examples

### Verbatim source values (quote block for planner/executor)

Every discrete value used below is quoted verbatim from source files opened this session. Any value not in this block is at planner discretion and must be confirmed before hard-coding.

```text
app/Jobs/PublishPostJob.php:27-45
  public const TIMEOUT_SECONDS = 900;
  public const LEASE_SECONDS = 1020;
  public const UNIQUE_FOR_SECONDS = self::LEASE_SECONDS;
  public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;
  public int $timeout = self::TIMEOUT_SECONDS;
  public int $tries = 3;
  public array $backoff = [10, 60, 300];

app/Jobs/PublishVideoJob.php:24-37
  public const TIMEOUT_SECONDS = 900;
  public const UNIQUE_FOR_SECONDS = 3600;
  public const OVERLAP_EXPIRES_AFTER_SECONDS = 1020;
  public int $tries = 3;
  public array $backoff = [10, 60, 300];

app/Jobs/PublishSocialreinsJob.php:26-32
  public const TIMEOUT_SECONDS = 900;
  public const LEASE_SECONDS = 1020;
  public int $tries = 1;

config/queue.php:50-61
  'postsyncer' => [
      'driver' => 'database',
      'queue' => env('POSTSYNCER_QUEUE', 'postsyncer'),
      'retry_after' => (int) env('POSTSYNCER_QUEUE_RETRY_AFTER', 960),
  ],

app/Support/Postsyncer/PostsyncerClient.php:24-32,582-595,622-628
  public const PUBLISH_RATE_LIMIT_WAIT_SECONDS = 120;
  private const RATE_LIMIT_BACKOFF_SECONDS = [30, 60, 60];
  private const RATE_LIMIT_MAX_WAIT_SECONDS = 60;
  $wait = $exception->retryAfter === null ? $backoff[$attempt] ?? 0 : $exception->retryAfter + 2;
  $wait = max(1, min($wait, self::RATE_LIMIT_MAX_WAIT_SECONDS));
  ->timeout(300)

app/Actions/Postsyncer/SyncScheduledPostsAction.php:36-45,84-87
  public const TERMINAL_GROUP_STATUSES = ['PUBLISHED', 'FAILED'];
  public const MAX_REQUESTS_PER_RUN = 20;
  public const RATE_LIMIT_FLOOR = 30;
  private const DAILY_CHECK_SHARE = 5;
  $this->postsyncerClient->forConfig(PostsyncerConfig::fromWorkspace($record->workspace), 0)

app/Support/Postsyncer/PublishState.php:70-74,227-233,269,335
  return $subject->publish_state === 'succeeded' && self::hasExistingPublicGroup($subject);
  $state = $progress['state'] ?? null;
  || ! in_array($state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)
  || ! in_array(($current['phase'] ?? null), ['uploading', 'creating', 'retryable'], true)
  'PostSyncer publish progress is invalid. Reconcile the '.$subjectNoun.' before retrying.'

app/Support/Postsyncer/LegacyPublishProgress.php:7,18,45-47
  private const MISSING_ACCOUNT_MARKER = 'No account id mapped for platform ';
  $progress['legacy_repair'] ?? null) === 'missing_account'
  $progress['legacy_repair'] = 'missing_account';

app/Models/Post.php:65-71 and app/Models/Video.php:62-68
  public const PUBLISH_STATES = [
      'idle',
      'queued',
      'running',
      'succeeded',
      'failed',
  ];

app/Models/SocialreinsGroup.php:32-36
  public const PENDING = 'pending';
  public const CREATED = 'created';
  public const REJECTED = 'rejected';

app/Support/Socialreins/SocialreinsResults.php:28-47
  public const OK = 'ok';
  public const FAILED = 'failed';
  public const PARTIAL = 'partial';
  public const UNKNOWN = 'unknown';
  public const WAITING = 'waiting';
  public const DELETED = 'deleted';

app/Data/Observability/PublishEventData.php:55,84,113,139,166
  stage: 'claim'    stage: 'checkpoint'    stage: 'retry'
  stage: 'finalize' stage: 'provider_http'
```

### Existing fail-closed guards to preserve verbatim

```php
// Source: app/Support/Postsyncer/PublishState.php:65-74,217-235
public static function alreadySucceeded(Post|Video $subject): bool
{
    return $subject->publish_state === 'succeeded'
        && self::hasExistingPublicGroup($subject);
}

$invalid = 'PostSyncer publish progress is invalid. Reconcile the '.$subjectNoun.' before retrying.';
if (($progress['version'] ?? null) !== 1
    || ! in_array($state, ['queued', 'running', 'failed', 'succeeded', 'uncertain'], true)) {
    throw new PostsyncerException($invalid);
}
```

### Bounded-wait re-release shape (conceptual, values above are verified; API names are discretion)

```php
// Conceptual only — Laravel mechanics cited; concrete exception/event names are planner discretion.
// Laravel: returning the job to the queue keeps the SAME job and increments attempts.
// Source: https://laravel.com/docs/13.x/queues#releasing-jobs
if ($providerSaidWait) {
    // PublishState re-enters at the waiting group; no JSON self-heal, no state flip.
    return $this->release($retryAfterSeconds); // D-14: no worker sleeping in the client
}
```

### Concurrency test skeleton (real PostgreSQL, per D-19)

```php
// Framework facts: RefreshDatabase + PostgreSQL are already the project default.
// Source: tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php:25-27; phpunit.xml (no DB override)
class PublishGroupFanoutConcurrencyTest extends TestCase
{
    use RefreshDatabase; // uses .env DB_CONNECTION=pgsql; CI postgres:17
    // Spawn sibling group jobs against the same subject; assert exactly one
    // public group is created and every other row fails its lease/run-token check.
}
```

## State of the Art

| Old Approach | Current Approach | When Changed | Impact |
|--------------|------------------|--------------|--------|
| Entire checkpoint state in `publish_progress` JSONB | Normalized `publish_groups` table with JSON mirror (Phase 3, D-01/D-02) | Planned Phase 3; precedent migration `2026_11_07_000001` | Group-granularity SQL queries and DB-level duplicate guard; column dropped in follow-up |
| One 300-second provider GET per publish | Short bounded polls + same-job re-release with delay/attempt (D-08/D-10) | Planned Phase 3 | Worker freed between polls; 900s timeout / 960s visibility envelope preserved |
| Shared provider quota, sync stops on 429 | In-client publish/sync buckets with reserved publish share (D-12–D-15) | Planned Phase 3 | Sync burst cannot consume publish allowance; no new named limiter |
| Serial `foreach` groups in one job | Parent orchestrator + one child job per group (D-16/D-20) | Planned Phase 3, after PUB-01 | Parallel groups with per-group leases; parent-only final transition |
| Repeated PostSyncer↔SocialReins routing fixes (#278–#286) | Routing matrix pinned in Phase 4 (SAFE-01/02) | Later phase | Out of scope here; do not bundle routing changes |

**Deprecated/outdated:**
- `.planning/codebase/CONCERNS.md` line numbers for the publish path (mapped 2026-11-21) — superseded by Phase 1/2 source changes; use source files directly.
- Reliance on PostSyncer create-side `Idempotency-Key` as a duplicate guarantee — provider ignores it on create; CM-side guard is authoritative (see Pitfall 6).
- `Sleep::for($wait)->seconds()` inside `PostsyncerClient::request()` as the 429 policy — replaced by job re-release (D-14).

## Assumptions Log

| # | Claim | Section | Risk if Wrong |
|---|-------|---------|---------------|
| A1 | PostSyncer has no usable status webhook completion mechanism, so PostSyncer must use bounded polls (D-08 calls provider webhook support "unverified") | Provider waits / Alternatives | If a webhook exists, a simpler completion path is available; costs an extra integration but does not break the locked choice |
| A2 | A provider create's multi-minute latency (source comment: "Multi-platform PostSyncer creates can take several minutes") is the dominant worker-hold time, so shortening the client timeout plus re-release is sufficient `[VERIFIED: comment at app/Support/Postsyncer/PostsyncerClient.php:623-624; ASSUMED: dominance]` | Summary / Pitfall 1 | If media download/upload dominates instead, poll tuning alone will not free workers enough |
| A3 | Laravel job re-release with a mutated payload preserves the attempt counter across releases on the database queue | Pattern 3 / Open Question 1 | If payload mutation does not persist, the explicit counter must live in the checkpoint row instead; plan needs a different hand-off |
| A4 | Existing `socialreins_groups` remains the settled-state source of truth while the new `publish_groups` table is the in-flight checkpoint for both providers | Open Question 3 | If the intent is to move settled state too, SocialReins readers (`SocialreinsResults`, webhook action, reconcile) need a larger migration |

## Open Questions (RESOLVED)

All five were resolved by focused reads of current source on 2026-11-30. No unresolved question remains; planner may treat these as grounded decisions.

1. **RESOLVED: Action→Job re-release hand-off uses a narrow retryable exception/result plus `$this->release($delay)`; the attempt counter comes from the worker, not from a mutated job property.**
   - **Verified mechanics:** `InteractsWithQueue::release($delay)` simply delegates to `$this->job->release($delay)` `[VERIFIED: vendor/laravel/framework/src/Illuminate/Queue/InteractsWithQueue.php:76-85]`; `DatabaseJob::release()` calls `deleteAndRelease()` and `DatabaseJob::attempts()` returns the database `attempts` column `[VERIFIED: vendor/laravel/framework/src/Illuminate/Queue/Jobs/DatabaseJob.php:44-72]`; `DatabaseQueue::release()` re-pushes `$job->payload` (the ORIGINAL serialized body) with `$job->attempts` `[VERIFIED: vendor/laravel/framework/src/Illuminate/Queue/DatabaseQueue.php:419-422]`.
   - **Therefore:** mutating a public job property before `release()` will NOT survive on the database queue. D-10's "attempt counter in the payload" must be implemented as the existing worker attempt count (`$this->job?->attempts()`, already passed into `handle()` as `$attempt` at `[VERIFIED: app/Jobs/PublishPostJob.php:225-267]` and `app/Jobs/PublishVideoJob.php:150-171]`, and already emitted in `PublishEventData::retry` payload at `[VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:483-500]`) plus an authoritative wait/poll counter stored in the `publish_groups` checkpoint row, which does survive re-release.
   - **Concrete design:** the Action throws one narrow retryable exception/returns one typed retry result carrying `$delaySeconds`; `PublishPostJob::handle()` / `PublishVideoJob::handle()` catch it and call `$this->release($delaySeconds)`; `PublishState::prepareProgress()` already resumes from the stored checkpoint at the waiting group `[VERIFIED: app/Support/Postsyncer/PublishState.php:313-392]` and `isCurrentRun()` fences stale deliveries `[VERIFIED: app/Jobs/PublishPostJob.php:311-322]`. No dedicated wait/resume job. Keep concrete constructor defaults for direct `new PublishPostAction(...)` call sites.
   - **Timeout tuning:** `tries = 3` and `backoff = [10, 60, 300]` are current `[VERIFIED: app/Jobs/PublishPostJob.php:38-45]`; because release increments attempts `[CITED: https://laravel.com/docs/13.x/queues#preventing-job-overlaps]`, raise `tries`/use `retryUntil()` so the application poll cap (discretion) governs, and stop treating the fixed `backoff` array as the poll schedule (D-10). `PublishSocialreinsJob` currently passes only `jobId`, no `attempt` `[VERIFIED: app/Jobs/PublishSocialreinsJob.php:54-60]`; add the same argument there if its bounded-poll fallback needs the counter.

2. **RESOLVED: one transaction and one row lock; validate the table row first, then write table row + JSON mirror atomically, then commit, then emit events.**
   - **Verified:** `saveProgressForRun()` wraps the subject `lockForUpdate()`, run-token/approval/lease/Telegram-request checks and the write in a single `DB::transaction`; the post branch writes `publish_progress` (and optionally `publish_claimed_at`), the video branch writes only `publish_progress`, and recorder calls are explicitly deferred to callers after the transaction returns `[VERIFIED: app/Support/Postsyncer/PublishState.php:114-177,179-212; app/Support/Observability/PublishEventRecorder.php:18-26]`.
   - **Concrete order inside that same lock:** (1) load the locked subject and validate the `publish_groups` row (missing/partial/corrupt throws via the D-05 fail-closed path before ANY write); (2) write the group row; (3) write the `publish_progress` JSON mirror on the same locked model; (4) commit. Row-before-mirror ordering is cosmetic because the transaction is atomic; **validate-before-write is not** — a corrupt row must never trigger a mirror write.
   - **Fail-closed behavior:** throw, leave `publish_state` untouched, emit the fail-closed publish event after the transaction returns, delegate resolution to the operator reconcile command. The JSON mirror is never read to repair the table (D-05).

3. **RESOLVED: `publish_groups` is the in-flight checkpoint for both providers; `socialreins_groups` stays the authoritative settled per-language result store. No second state machine.**
   - **Verified:** the existing table holds `workspace_id`, polymorphic `subject_type`/`subject_id`, `language`, `sequence`, unique `idempotency_key`, `state` (`pending`/`created`/`rejected`), `request`, `group_id`, `expected_targets`, `retry_attempt`, `results`, `error` with unique `(subject_type, subject_id, language, sequence)` `[VERIFIED: database/migrations/2026_11_07_000001_create_socialreins_groups_table.php:11-39; app/Models/SocialreinsGroup.php:30-46]`; `SocialreinsResults::rowsOf()`/`byPlatform()`/`groupComplete()` read those rows `[VERIFIED: app/Support/Socialreins/SocialreinsResults.php:49-58,334-396]`; `PublishToSocialreinsAction` and `ResolveSocialreinsGroupAction` write them `[VERIFIED: app/Actions/Socialreins/PublishToSocialreinsAction.php:23-40; app/Actions/Socialreins/ResolveSocialreinsGroupAction.php:79-100]`; `SettleSocialreinsSubjectAction` derives the subject's final `publish_state` from them `[VERIFIED: app/Actions/Socialreins/SettleSocialreinsSubjectAction.php:23-77]`.
   - **Concrete boundary:** SocialReins publishes get a `publish_groups` checkpoint row (slot/sequence, lease/run token, payload hash, phase) alongside their existing `socialreins_groups` row; the latter remains the source for `group_id`, `expected_targets`, per-target results and webhook settlement. D-03's "reuses/extends its existing group state" means extending the existing SocialReins writers to also checkpoint into `PublishState`, NOT replacing them. Do not reuse the `socialreins_groups.idempotency_key` as the new table's unique key — D-07 requires its own stable slot + sequence. The existing `SettleSocialreinsSubjectAction` remains the only final-state writer for SocialReins subjects; the D-17 parent aggregation applies to the PostSyncer fan-out. No boundary decision remains open; column/index details stay at planner discretion per CONTEXT.md.

4. **RESOLVED: conflict flagged — D-13 and a purely in-client/global bucket ARE incompatible; the smallest contract-preserving mechanism is a private cache-backed counter inside each client, keyed by provider + job class. Do not introduce a new seam.**
   - **Verified constraint collision:** D-13 forbids a new `ProviderRateLimiter` seam, Action changes and Laravel named limiters; D-15 requires a global bucket per provider. But `PostsyncerClientFactory`/`SocialreinsClientFactory` are bound with `bind()` (not `singleton()`) `[VERIFIED: app/Providers/AppServiceProvider.php:51-54]`, and `forConfig()`/`forLanguage()` return fresh `new PostsyncerClient(...)` / `new SocialreinsClient(...)` instances `[VERIFIED: app/Support/Postsyncer/PostsyncerClientFactory.php:20-34; app/Support/Socialreins/SocialreinsClientFactory.php:20-34]`. Instance or static state is therefore per-instance/per-process and **cannot** be global across workers.
   - **Smallest contract-preserving mechanism:** inside each client class, a private cache-backed counter/lock keyed `postsyncer:publish`, `postsyncer:sync`, `socialreins:publish`, `socialreins:sync`, reserved through `Cache::lock()`/atomic increment. No new interface or class, no `RateLimiter::for()` registration, no Action change, no contract signature change: the existing `forConfig($config, int $rateLimitWaitSeconds)` discriminator already separates the classes (`0` = sync, `>0` = publish) `[VERIFIED: app/Contracts/PostsyncerClientContract.php:19-28; app/Actions/Postsyncer/SyncScheduledPostsAction.php:84-87; app/Actions/Postsyncer/PublishPostAction.php:141-150]`. Production cache is `CACHE_STORE=database` with the cache/locks table migration present `[VERIFIED: config/cache.php; .env.example; database/migrations/0001_01_01_000001_create_cache_table.php]`; tests use `CACHE_STORE=array` `[VERIFIED: phpunit.xml]`, so unit tests need no external service.
   - **Explicit conflict note:** this does add a shared cache dependency inside the client. If Harun judges that to violate the spirit of "buckets live inside the clients" (D-13), the only alternative is per-process static counters, which are NOT global and would violate D-15. That tradeoff must be renegotiated openly; do NOT silently substitute a per-process approximation or add a `ProviderRateLimiter` class.

5. **RESOLVED: the parent re-checks all child rows against the frozen `planned_groups` (the `allPlannedGroupsCompleted` predicate); no last-child counter or DB trigger is needed.**
   - **Verified precedents:** there is no `isSettled` method in `SocialreinsResults`; the closest are `SocialreinsResults::groupComplete()` (compares final targets against `expected_targets`) `[VERIFIED: app/Support/Socialreins/SocialreinsResults.php:366-396]`, `SettleSocialreinsSubjectAction::unfinishedRows()` `[VERIFIED: app/Actions/Socialreins/SettleSocialreinsSubjectAction.php:195-222]`, and `EnqueueSocialreinsPublishAction::isSettledAndClean()` `[VERIFIED: app/Actions/Socialreins/EnqueueSocialreinsPublishAction.php:168-177]`. The PostSyncer path already has exactly the needed predicate: `allPlannedGroupsCompleted()` requires a `planned_groups` array, `current === null`, and every planned index/group_key present in completed groups `[VERIFIED: app/Actions/Postsyncer/PublishPostAction.php:3495-3510; app/Actions/Postsyncer/PublishVideoAction.php:1983-1998]`.
   - **Concrete design:** after each child completion, the parent queries all workspace-scoped `publish_groups` rows for the subject under lock and applies that same predicate: every planned slot has a terminal row and no row still has an in-flight `current`. A SocialReins child row counts as terminal when `expected_targets` is satisfied per `groupComplete()`. Stuck children are detected from their own lease/run token (D-20) and the poll cap path (D-11), not from an atomic child counter. If any child is failed/uncertain/capped, the parent does NOT flip `publish_state` to `succeeded`, records the outcome, and routes to operator reconcile (D-18/D-11). The parent remains the sole final-state writer (D-17).

## Environment Availability

| Dependency | Required By | Available | Version | Fallback |
|------------|------------|-----------|---------|----------|
| PHP runtime | Entire app | ✓ | 8.5.11 (`^8.3` declared) | — |
| Composer | Dev tooling | ✓ | 2.11.2 | — |
| `laravel/framework` | Queues, DB, HTTP | ✓ | v13.40.0 installed | — |
| Pest | All tests | ✓ | 5.3.5 | — |
| PostgreSQL 17 | Test DB (row locks, JSONB, unique indexes) | ✓ via Docker container `gsd-testing-pg` (`postgres:17`) | 17 | — |
| `psql` / `pg_isready` CLI | Manual DB probing | ✗ | — | Use Docker exec into `gsd-testing-pg`, or rely on Pest connection via `.env` |
| Docker | Disposable test DB | ✓ | Docker Desktop | — |
| Node / npm | Frontend (untouched) | ✓ | v24.21.0 / 12.1.0 | — |
| New external packages | — | not needed | — | — |

**Missing dependencies with no fallback:** none.
**Missing dependencies with fallback:** `psql`/`pg_isready` binaries are absent, but Docker provides PostgreSQL 17 and the project's documented disposable-DB workflow uses `.env` + Pest (`docs/getting-started/local.md:95-126`).

## Validation Architecture

> Included because `.planning/config.json` has no `workflow.nyquist_validation` key (absent = enabled).

### Test Framework

| Property | Value |
|----------|-------|
| Framework | Pest 5.3.5 |
| Config file | `phpunit.xml` (Unit + Feature suites; deliberately no `DB_CONNECTION` override; `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`) |
| Quick run command | `php -d memory_limit=1G ./vendor/bin/pest --filter=PublishStateTest` |
| Full suite command | `php -d memory_limit=1G ./vendor/bin/pest` (serial, dedicated PostgreSQL test DB) |
| Gates | `./vendor/bin/pint --test`; `./vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 7) |

### Phase Requirements → Test Map

| Req ID | Behavior | Test Type | Automated Command | File Exists? |
|--------|----------|-----------|-------------------|-------------|
| PUB-01 | New table dual-write; group rows queryable by slot/sequence; corrupt/missing row fails closed with event and untouched `publish_state` | unit + feature (real DB) | `php -d memory_limit=1G ./vendor/bin/pest --filter=PublishGroups` | ❌ Wave 0 |
| PUB-02 | Bounded provider wait; job re-released with delay + attempt; re-enters at waiting group; cap → uncertain + event, no state flip | unit (interface fake) + job test | `php -d memory_limit=1G ./vendor/bin/pest --filter=PublishWait` | ❌ Wave 0 |
| PUB-03 | Sync bucket cannot consume publish reserve; publish 429 re-releases with `Retry-After`, no client sleep | unit (fake clock/cache) | `php -d memory_limit=1G ./vendor/bin/pest --filter=RateLimitBucket` | ❌ Wave 0 (no `SyncScheduledPostsActionTest.php` exists) |
| PUB-04 | One child per group; sibling concurrency produces exactly one public group; parent sole final writer; all-or-nothing on child failure | feature (real PostgreSQL, row locks + unique constraints) | `php -d memory_limit=1G ./vendor/bin/pest --filter=PublishGroupFanoutConcurrency` | ❌ Wave 0 |
| ARCH-04 / Phase 2 regression | Duplicate guard + fail-closed plan drift, post and video | permanent golden + invariant | `php -d memory_limit=1G ./vendor/bin/pest --filter='PublishPathGoldenTest\|PublishInvariantsTest'` | ✅ existing, must stay UNCHANGED |
| PUB-01..04 | Full regression including console commands and SocialReins suites | full suite | `php -d memory_limit=1G ./vendor/bin/pest` | ✅ framework exists |

### Sampling Rate

- **Per task commit:** quick filtered Pest command relevant to the task + `./vendor/bin/pint --test` + `./vendor/bin/phpstan analyse --memory-limit=1G` (CLAUDE.md).
- **Per wave merge:** full `./vendor/bin/pest` (serial, PostgreSQL).
- **Phase gate:** full suite green, golden + invariant unchanged, then Harun's in-chat go before each PR merge.

### Wave 0 Gaps

- [ ] `database/migrations/<new>_create_publish_groups_table.php` — additive schema with unique slot/sequence index (D-01/D-07).
- [ ] `app/Models/PublishGroup.php` (optional) — thin model, workspace-scoped; no repository layer (D-06).
- [ ] `tests/Unit/Support/Postsyncer/PublishStateTableTest.php` — dual-write + fail-closed invariants (PUB-01).
- [ ] `tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php` and a sync-action bucket test — publish reserve (PUB-03).
- [ ] `tests/Unit/Jobs/PublishWaitRereleaseTest.php` — delay/attempt hand-off and cap event (PUB-02).
- [ ] `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` — real PostgreSQL sibling jobs (PUB-04).
- [ ] Shared concurrency fixtures (workspace + configured PostSyncer settings) in `tests/Concerns/` or `tests/Fixtures/`.
- [ ] Confirm test DB connection: `.env` must point `DB_CONNECTION=pgsql` at the disposable DB per `docs/getting-started/local.md`; `gsd-testing-pg` container is already running.

## Security Domain

> Included because `security_enforcement` is absent in `.planning/config.json` (absent = enabled).

### Applicable ASVS Categories

| ASVS Category | Applies | Standard Control |
|---------------|---------|-----------------|
| V2 Authentication | no | No new auth surface; workspace identity comes from existing middleware/tenant context |
| V3 Session Management | no | No session changes |
| V4 Access Control | yes | Every new query workspace-scoped: `foreignId('workspace_id')` on `publish_groups` + `BelongsToWorkspace`; SAFE-03 will add a CI guard in Phase 4 |
| V5 Input Validation | yes | `PublishState::assertProgressShape()` verbatim enum set `['queued', 'running', 'failed', 'succeeded', 'uncertain']` and phases `['uploading', 'creating', 'retryable']`; fail closed on bad rows (D-05) |
| V6 Cryptography | no | No new crypto; keep existing signed webhook verification and encrypted workspace tokens |
| V7 Logging & Data Protection | yes | `PublishEventData` carries ids/stages/durations only — never tokens, config objects or bodies; recorder writes through the one seam |

### Known Threat Patterns for Laravel/PostgreSQL publish path

| Pattern | STRIDE | Standard Mitigation |
|---------|--------|---------------------|
| Duplicate public group from concurrent siblings | Tampering / Integrity | Unique index on `(subject_type, subject_id, slot, sequence)` + `lockForUpdate()` + run-token/lease checks in `PublishState`; parent-only final transition (D-17/D-19) |
| Cross-workspace read/write via new table | Information disclosure | Workspace FK + scoped queries; no `workspace_id`-less `PublishEvent` writes (recorder injects explicitly) `[VERIFIED: app/Support/Observability/PublishEventRecorder.php:56-65]` |
| Corrupt/partial row silently changing behavior | Tampering | Fail closed, event recorded, operator reconcile only (D-05) |
| Worker exhaustion via 300s provider wait | Denial of service | Bounded client timeout + job re-release; no `Sleep::for()` in client (D-08/D-14) |
| Late snapshot overwriting newer webhook | Tampering | `SocialreinsResults` monotonic rank + `reset_at` merge (Pitfall 9) |
| Secret leakage through new events/logs | Information disclosure | Recorder DTO payload contract; encrypted workspace settings stay in `settings.socialreins` |

## Sources

### Primary (HIGH confidence)
- Source files read directly this session: `app/Support/Postsyncer/PublishState.php`, `PlanReconciler.php`, `PublishGroup.php`, `LegacyPublishProgress.php`, `PostsyncerClient.php`, `app/Support/Socialreins/SocialreinsClient.php`, `SocialreinsConfig.php`, `SocialreinsResults.php`, `app/Models/{Post,Video,SocialreinsGroup}.php`, `app/Contracts/{PostsyncerClientContract,SocialreinsClientContract}.php`, `app/Jobs/{PublishPostJob,PublishVideoJob,PublishSocialreinsJob}.php`, `app/Actions/Postsyncer/SyncScheduledPostsAction.php`, `app/Actions/Socialreins/{ApplySocialreinsWebhookAction,ReconcileSocialreinsGroupsAction}.php`, `app/Actions/Postsyncer/PublishPostAction.php` (lines 1-440), `app/Support/Observability/PublishEventRecorder.php`, `app/Data/Observability/PublishEventData.php`, `config/queue.php`, `routes/console.php`, `database/migrations/2026_11_07_000001_create_socialreins_groups_table.php`.
- Project decisions: `.planning/phases/03-publish-progress-throughput/03-CONTEXT.md` (all D-01..D-20), `.planning/REQUIREMENTS.md`, `.planning/STATE.md`, `CLAUDE.md`.

### Secondary (MEDIUM confidence)
- `https://laravel.com/docs/13.x/queues` — job release, unique jobs, WithoutOverlapping, rate limiting, database queue `retry_after` semantics (fetched this session; cached in research-store).
- `https://www.postgresql.org/docs/current/sql-select.html` — `FOR UPDATE` locking clause semantics (fetched this session; cached in research-store).
- `docs/guides/postsyncer.md`, `docs/getting-started/local.md`, `docs/adr/0001-webhook-not-polling.md`, `.planning/codebase/CONCERNS.md` (stale line numbers noted), `phpunit.xml`, `phpstan.neon`, `composer.json`, `vendor/composer/installed.json`.

### Tertiary (LOW confidence)
- `[ASSUMED]` items in the Assumptions Log (A1–A4); concrete poll interval/cap/bucket sizes remain planner discretion by CONTEXT.md and are not asserted as facts.

## Metadata

**Confidence breakdown:**
- Standard stack: HIGH — versions and installed packages read from `composer.json`, `vendor/composer/installed.json` and CLI this session; no new packages proposed.
- Architecture: HIGH for current architecture (source files read in full where relevant); MEDIUM for the proposed mechanics, since Laravel release/payload behavior is cited from official docs but the in-repo hand-off is yet to be designed.
- Pitfalls: HIGH — each is anchored to a verbatim source value or an explicit locked decision; the one stale-audit pitfall is verified by direct comparison.

**Research date:** 2026-11-30
**Valid until:** 2026-12-30 (stable architecture; re-check Laravel docs only if a framework minor is upgraded)
