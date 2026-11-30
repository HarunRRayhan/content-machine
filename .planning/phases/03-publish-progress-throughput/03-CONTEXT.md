# Phase 3: Publish Progress & Throughput - Context

**Gathered:** 2026-11-30
**Status:** Ready for planning

<domain>
## Phase Boundary

Publish progress becomes normalized, queryable, and resilient, and a publish no longer ties up a
queue worker on a single provider wait. Concretely: a normalized per-group `publish_groups` table
replaces the `publish_progress` JSON column as the source of truth (PUB-01); PostSyncer waits become
short polls with job re-release while SocialReins stays webhook-first (PUB-02); scheduled status-sync
gets its own rate-limit bucket so it cannot starve publishes (PUB-03); and a multi-group post fans out
into per-group jobs with duplicate guards proven under concurrency (PUB-04).

Explicitly **not** in this phase: PostSyncer↔SocialReins routing rules (SAFE-01/02, Phase 4),
flipping the default `publish_driver` (project-level operational decision), a new API/MCP surface
(`publish_progress` stays private), removing the JSON column (deferred follow-up once all readers
move), and changing publish outcomes — all public success semantics stay all-or-nothing.

</domain>

<decisions>
## Implementation Decisions

### Progress table (PUB-01)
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

### Provider waits (PUB-02)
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

### Rate-limit fairness (PUB-03)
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

### Group fan-out (PUB-04)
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

### Carried forward (not re-decided)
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
- Exact table name, column set, index choices, and payload JSON shape — provided stable slot +
  sequence identity and a separate payload hash are preserved (D-01, D-07).
- Concrete poll interval, attempt cap, and `Retry-After` padding within the 900s job timeout / 960s
  visibility window (D-08, D-10, D-11).
- Bucket sizes, reserve ratio, and the in-client bucket implementation (D-12–D-15).
- Child-job payload shape and how the parent detects all children settling, as long as the parent is
  the sole final-state writer (D-16, D-17).
- Exact concurrent-test scenarios, provided both the duplicate-delivery guard and the normalized
  progress invariants are exercised (D-19).

</decisions>

<canonical_refs>
## Canonical References

**Downstream agents MUST read these before planning or implementing.**

### Process and scope
- `CLAUDE.md` — Action/DTO/Contracts rules, testing gates, workspace scoping, and the Harun in-chat review gate applying to every PR in this phase
- `.planning/ROADMAP.md` §"Phase 3: Publish Progress & Throughput" — goal, dependencies, four success criteria, PUB-01→PUB-04 ordering
- `.planning/REQUIREMENTS.md` §"Publish Throughput" — PUB-01..04 definitions; traceability maps them to Phase 3
- `.planning/PROJECT.md` — brownfield context, publish semantics and constraints, non-locked design-spec note
- `.planning/STATE.md` — Phase 1/2 completion context, chat gate, PUB-01→PUB-04 ordering concern

### Codebase audits and patterns
- `.planning/codebase/CONCERNS.md` — the audit behind this phase: JSON progress in one column, 300s blocking GET, rate-limit starvation, serial per-group loops, fragile duplicate guard
- `.planning/codebase/ARCHITECTURE.md` — layer map, Action/DTO/Contracts patterns, publish data flow, queue discipline
- `.planning/codebase/INTEGRATIONS.md` — PostSyncer/SocialReins clients, per-workspace encrypted credentials, 120s shared wait budget, queue workers

### Prior phase decisions
- `.planning/phases/01-publish-observability-monitoring/01-CONTEXT.md` — recorder seam, correlation identifiers, provider HTTP events, retention/reporting constraints
- `.planning/phases/02-publish-path-decomposition/02-CONTEXT.md` — `PublishState` boundary, plan-hash ownership, client contracts, golden tests, direct-constructor compatibility

### In-repo docs and historical decisions
- `docs/adr/0001-webhook-not-polling.md` — locked for Telegram; its webhook-over-polling principle informs D-08/D-09 but is not a PostSyncer decision
- `docs/adr/0002-operational-secrets-outside-app-env.md` — locked; integration credentials stay per-workspace encrypted in the DB
- `docs/architecture/overview.md` — canonical in-repo architecture overview
- `docs/guides/postsyncer.md` — operator reconciliation procedures the uncertain-outcome path must preserve
- `docs/superpowers/specs/2026-08-25-postsyncer-in-cm-design.md` — historical design snapshot; "Decisions (locked)" is NON-locked

### Code touched or reused
- `app/Support/Postsyncer/PublishState.php` — the shared boundary extended to own table + JSON dual-write (D-06)
- `app/Support/Postsyncer/LegacyPublishProgress.php` — legacy repair markers; existing shape of the JSON progress
- `app/Support/Postsyncer/PostsyncerClient.php` — 300s GET, `PUBLISH_RATE_LIMIT_WAIT_SECONDS = 120`, Retry-After backoff, bucket home (D-08, D-13, D-14)
- `app/Support/Socialreins/SocialreinsClient.php` — status GET and provider HTTP events; webhook-first path (D-09, D-13)
- `app/Support/Socialreins/SocialreinsConfig.php` — reads `publish_progress`; per-language client derivation
- `app/Support/Socialreins/SocialreinsResults.php` — settled-vs-webhook result precedence; keep a late snapshot from overwriting a newer webhook
- `app/Actions/Socialreins/ApplySocialreinsWebhookAction.php` — the signed webhook settlement path reused for SocialReins completion (D-09)
- `app/Actions/Postsyncer/SyncScheduledPostsAction.php` — current zero-wait 429 behavior; the sync bucket consumer (D-12, D-15)
- `app/Jobs/PublishPostJob.php`, `app/Jobs/PublishVideoJob.php`, `app/Jobs/PublishSocialreinsJob.php` — re-release mechanics and group child jobs (D-10, D-16, D-20)
- `database/migrations/2026_11_07_000001_create_socialreins_groups_table.php` — precedent for D-01/D-07 (polymorphic subject, sequence, idempotency key, state, expected_targets)
- `config/queue.php` — postsyncer connection, 960s retry_after; job timeout budget for re-release (D-08, D-10)
- `routes/console.php` — scheduler cadence for status-sync and reconcile commands

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets
- `database/migrations/2026_11_07_000001_create_socialreins_groups_table.php` — the exact precedent for a normalized per-group table: polymorphic subject, stable `sequence`, unique idempotency key, state machine, `expected_targets`. D-01/D-07 extend this shape.
- `app/Support/Postsyncer/PublishState.php` — Phase 2's shared collaborator already owns the progress read-modify-write, lease checks, and duplicate guard; D-06 extends it instead of creating a parallel writer.
- `app/Support/Observability/PublishEventRecorder.php` — existing seam for the fail-closed and cap-reached events (D-05, D-11) with job/content/token correlation intact.
- `app/Actions/Socialreins/ApplySocialreinsWebhookAction.php` + `app/Support/Socialreins/WebhookSignature.php` — signed webhook settlement already working; D-09 makes it the primary completion signal.
- `app/Actions/Postsyncer/SyncScheduledPostsAction.php` — already stops on 429 with zero wait; D-12–D-15 partition its budget from publishes without changing its contract.
- `app/Contracts/PostsyncerClientContract.php` / `SocialreinsClientContract.php` — Phase 2 interfaces; D-13 puts buckets behind them so tests keep faking the interface, not the HTTP layer.
- `LegacyPublishProgress.php` — existing legacy-repair marker convention; the JSON mirror must keep these markers valid until the column is dropped.

### Established Patterns
- Action pattern with constructor injection and one `handle()`; thin orchestrators calling one collaborator per responsibility (CLAUDE.md).
- External integrations behind `app/Contracts` interfaces bound in `app/Providers/AppServiceProvider.php`, injected into Actions.
- Additive-only migrations; no destructive schema changes.
- Pest serial on a dedicated PostgreSQL test database; `Http::fake` plus interface-faked tests layered alongside (D-19 adds real-DB concurrency tests).
- Permanent golden/characterization tests from Phase 2 must pass unchanged after every change.
- Workspace scoping via `BelongsToWorkspace` / `CurrentWorkspace`; every new query on the table must be scoped.
- Queue discipline: dedicated `postsyncer` connection/queue, 900s timeout / 960s visibility; jobs take `(Model $model, array $options)` and only call Actions.

### Integration Points
- `app/Actions/Postsyncer/PublishPostAction.php` and `PublishVideoAction.php` — orchestrators where parent fan-out, bucket selection, and cap handling connect.
- `app/Support/Postsyncer/PublishState.php` — where group rows, per-group leases, JSON dual-write, and fail-closed validation meet.
- `app/Jobs/PublishPostJob.php`, `PublishVideoJob.php`, `PublishSocialreinsJob.php` — re-release/resume and per-group child jobs.
- `app/Models/Post.php` / `Video.php` — `publish_progress` cast and `publish_state` column during dual-write.
- `app/Actions/Socialreins/ApplySocialreinsWebhookAction.php` — webhook completions arriving while group jobs poll.
- `app/Console/Commands/` + `routes/console.php` — reconcile and status-sync commands consuming the new buckets.
- `tests/Unit/Actions/Postsyncer/`, `tests/Feature/Socialreins/` — home of the golden suite and the new concurrent guard tests.

**Caution:** every file above is on the publish path — CLAUDE.md's Harun-in-chat review gate applies before merge, and D-18's all-or-nothing semantics must survive every change.

</code_context>

<specifics>
## Specific Ideas

- "One fix lands once" is the acceptance test for shared state: a change to checkpointing, rate limits, or the duplicate guard must require editing one owner (`PublishState` / the provider client), not both publish paths.
- Correlation remains the through-line: log lines, `publish_events` rows, and Sentry reports keep sharing job id + content id + operation/run token through the new poll and fan-out paths.
- "Zero duplicate deliveries under concurrent execution" is the bar for PUB-04 — not just passing the existing sequential golden tests.
- No em dashes in user-facing copy (project process constraint).

</specifics>

<deferred>
## Deferred Ideas

None raised as new capabilities during discussion. The following are explicitly deferred boundaries, not Phase 3 work:

- **Drop the `publish_progress` JSON column** — follow-up after Phase 3 once every reader has migrated to `publish_groups` (D-02).
- **PostSyncer webhook completion** — possible later if provider webhook support is confirmed; ADR-0001 is Telegram-only (D-08).
- **PostSyncer↔SocialReins routing rules** — Phase 4 (SAFE-01/02).
- **Flipping the default `publish_driver`** — project-level operational decision for Harun, out of scope milestone-wide.

</deferred>

---

*Phase: 3-Publish Progress & Throughput*
*Context gathered: 2026-11-30*
