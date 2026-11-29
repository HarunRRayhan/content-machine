# Phase 2: Publish Path Decomposition - Context

**Gathered:** 2026-11-30
**Status:** Ready for planning

<domain>
## Phase Boundary

The publish path becomes safely changeable without changing publish behavior. Lease, progress
checkpoint, duplicate-guard, reconciliation, and media logic become focused collaborators under
`app/Support/Postsyncer/` shared by the post and video paths (ARCH-01, ARCH-02); the PostSyncer and
SocialReins clients sit behind `app/Contracts` interfaces injected into Actions (ARCH-03); and the
duplicate-delivery guard and fail-closed plan-hash check stay proven by dedicated tests after every
change (ARCH-04). `PublishPostAction` and `PublishVideoAction` end up as orchestrators.

Explicitly **not** in this phase: `publish_progress` JSON normalization (PUB-01, Phase 3), bounded
provider waits / per-group fan-out (PUB-02..04, Phase 3), PostSyncer↔SocialReins routing rules
(SAFE-01/02, Phase 4), and flipping the default `publish_driver` (out of scope project-wide).
Phase 2 is behavior-preserving extraction only.

</domain>

<decisions>
## Implementation Decisions

### Shared publish-state collaborator (ARCH-02)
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

### Provider client contracts (ARCH-03)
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

### Extraction sequence and PR pacing (ARCH-01)
- **D-13:** Extract the shared publish state (lease/checkpoint/guards) first; media resolution and
  plan reconciliation follow.
- **D-14:** One extraction per PR, merged sequentially with the full Postsyncer Pest suites green
  before the next extraction starts — no stacked/batch series.
- **D-15:** Land the client contracts as a separate no-behavior-change PR before the state
  extraction (do not bundle them into the first extraction PR).
- **D-16:** Every publish-path PR in the series waits for Harun's explicit in-chat go before merge
  (CLAUDE.md shipping rule); one approval does not cover the whole series.

### Invariant test strategy (ARCH-04)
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

### Carried forward (not re-decided)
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

</decisions>

<canonical_refs>
## Canonical References

**Downstream agents MUST read these before planning or implementing.**

### Process and scope
- `CLAUDE.md` — Action/DTO/Contracts rules, testing gates, and the Harun in-chat review gate that
  applies to every PR in this phase
- `.planning/ROADMAP.md` §"Phase 2: Publish Path Decomposition" — goal, dependencies, four success
  criteria
- `.planning/REQUIREMENTS.md` §"Publish Architecture" — ARCH-01..04 definitions; traceability table
  maps them to Phase 2
- `.planning/PROJECT.md` — brownfield context, publish-path constraints, Key Decisions table
  (including the non-locked design-spec note)
- `.planning/STATE.md` — Phase 1 completion context and pending concerns (chat gate, PUB-01→PUB-04
  ordering)

### Codebase audits and patterns
- `.planning/codebase/CONCERNS.md` — the audit that produced ARCH-01..04: god-class Actions, missing
  DI on publish clients, JSON progress state, duplicate guard and fail-closed plan hash, video-path
  parity gap
- `.planning/codebase/ARCHITECTURE.md` — layer map, Action/DTO/Contracts patterns, publish data flow
- `.planning/codebase/INTEGRATIONS.md` — PostSyncer/SocialReins clients, per-workspace encrypted
  config, per-language SocialReins instances, queue workers
- `.planning/codebase/STACK.md` — Pest/Larastan/Pint/frontend gates that must stay green after each
  extraction
- `.planning/codebase/TESTING.md` — existing test layout and conventions for the golden suite
- `.planning/phases/01-publish-observability-monitoring/01-CONTEXT.md` — decisions carried forward:
  recorder seam, constructor defaults, instrumentation scope, correlation identifiers

### In-repo docs and historical decisions
- `docs/architecture/overview.md` — canonical in-repo architecture overview
- `docs/guides/postsyncer.md` — operator reconciliation procedures for uncertain publishes that the
  refactor must not break
- `docs/superpowers/specs/2026-08-25-postsyncer-in-cm-design.md` — historical design snapshot; its
  "Decisions (locked)" table is NON-locked — constraints only, not ADR-grade requirements
- `docs/adr/0001-webhook-not-polling.md` — locked; Telegram-path background, not in Phase 2 scope
- `docs/adr/0002-operational-secrets-outside-app-env.md` — locked; integration credentials stay
  per-workspace encrypted in the DB, not in app `.env`

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets
- `app/Support/Observability/PublishEventRecorder.php` — Phase 1's single recording seam; injected
  into the new `PublishState` so claim/checkpoint/retry/finalize events keep firing (D-07)
- `app/Support/Postsyncer/LegacyPublishProgress.php` — existing progress helper that `PublishState`
  consolidates rather than reimplements
- `app/Support/Postsyncer/PostPublishPlanner.php`, `VideoPublishPlanner.php` — existing plan
  builders; plan-hash metadata they produce feeds the fail-closed check (D-18)
- `app/Support/Postsyncer/MediaUrlResolver.php` — existing media-resolution collaborator to extract
  behind the orchestrator after publish state
- `app/Contracts/PexelsProvider.php` and the `app/Support/*/*Contract.php` family — binding
  precedent for D-09–D-10 (`AppServiceProvider`)
- `app/Support/Socialreins/SocialreinsClient.php` — per-language client instance pattern that the
  contract factory method must expose (D-11)

### Established Patterns
- Action pattern with constructor injection and a single `handle()`; thin orchestrators call one
  collaborator per responsibility (CLAUDE.md)
- External integrations behind `app/Contracts` interfaces bound in
  `app/Providers/AppServiceProvider.php`, constructor-injected into Actions
- Additive-only migrations in `database/migrations/`; no schema change needed for Phase 2
- `Http::fake` in existing publish-path tests; new interface-faked tests layer alongside (D-19)

### Integration Points
- `app/Actions/Postsyncer/PublishPostAction.php` (~4.2k lines) and
  `app/Actions/Postsyncer/PublishVideoAction.php` (~2.6k lines) — the two orchestrators to slim; both
  remain the public entry points for existing call sites
- `app/Support/Postsyncer/` — destination for `PublishState` and subsequent extracted collaborators
- `app/Contracts/` + `app/Providers/AppServiceProvider.php` — new client contracts and their bindings
- `app/Actions/Postsyncer/SyncScheduledPostsAction.php`,
  `app/Actions/Socialreins/PublishToSocialreinsAction.php` — other direct client-instantiation sites
  the contracts must cover (per CONCERNS.md)
- `tests/Unit/Actions/Postsyncer/`, `tests/Feature/Socialreins/` — suites that must stay green after
  every extraction; home of the golden suite (D-17, D-20)

**Caution:** every file above is on the publish path — CLAUDE.md's Harun-in-chat review gate applies
before merge, and behavior must not change, only its organization.

</code_context>

<specifics>
## Specific Ideas

- Correlation is the invariant of the observability layer: `PublishState` must emit through the
  recorder so log lines, `publish_events` rows, and Sentry reports keep sharing job id + content id
  + operation/run token.
- "One fix lands once" is the acceptance test for the shared state: a change to the duplicate guard
  or checkpoint logic must require editing `PublishState`, not both Actions.
- Golden tests are permanent, not scaffolding — they are the proof that orchestrators still behave
  like the monolith after all extractions.

</specifics>

<deferred>
## Deferred Ideas

None — discussion stayed within phase scope. Boundaries explicitly deferred to later phases:
`publish_progress` normalization and per-group fan-out (Phase 3), routing matrix and workspace-scope
guard (Phase 4), and the `publish_driver` cutover flip (project-level operational decision).

</deferred>

---

*Phase: 2-Publish Path Decomposition*
*Context gathered: 2026-11-30*
