---
phase: "02"
slug: "publish-path-decomposition"
status: verified
# threats_open = count of OPEN threats at or above workflow.security_block_on severity (the blocking gate)
threats_open: 0
asvs_level: 1
block_on: high
created: "2026-11-30"
---

# Phase 02 — Security

> Per-phase security contract: threat register, accepted risks, and audit trail.
> Verified from the plan-time threat registers in all five PLAN.md files (02-01 … 02-05)
> against the implemented code; all SUMMARY.md `## Threat Flags` sections report none.
> Audited 2026-11-30 at ASVS L1 with `block_on: high`.

---

## Trust Boundaries

| Boundary | Description | Data Crossing |
|----------|-------------|---------------|
| test harness → publish path | Pest drives real Actions against `Http::fake` providers and a real Postgres DB | Crafted factory data crosses into publish state writes |
| publish path → publish_events / publish log | Recorder seam emits ids/statuses/stages from within a faked publish run | Correlation ids, group keys, counts, phases only — no credentials or bodies |
| queue worker → provider contracts | Contracts/factories resolve on workers with no request-scoped singleton | Per-workspace encrypted config passed into factories by the caller |
| publish Action → PublishState → DB / recorder | Orchestrators pass workspace/config/progress/run token into one path-aware collaborator | Progress RMW under `lockForUpdate()`, recorder emission only after commit |
| plan hash → in-flight publish rows | Stored `plan_hash`/`planned_groups` written by the monolith, read by PlanReconciler | Canonical hash must stay byte-identical or healthy publishes fail closed |
| media resolution → external Drive URLs | Collaborator maps content to signed URLs | Signed URLs must match the pre-extraction resolver; uncertain stays operator-only |

---

## Threat Register

| Threat ID | Category | Component | Severity | Disposition | Mitigation | Status |
|-----------|----------|-----------|----------|-------------|------------|--------|
| T-2-01 | Tampering | PublishPathGoldenTest baseline | medium | mitigate | Golden baseline pins both paths' `publish_state`/`publish_error`/`publish_progress` shape, HTTP sequence and stage order (`PublishPathGoldenTest.php`); re-run unchanged at every PR. | closed |
| T-2-02 | Tampering | PublishInvariantsTest duplicate guard | high | mitigate | `PublishState::alreadySucceeded()` called at the top of both Actions; named duplicate-after-success tests with a 500 "must not publish" fake assert `Http::assertNothingSent()` for post and video, including no-groups cases. | closed |
| T-2-03 | Tampering / Information Disclosure | AppServiceProvider contract bindings | high | mitigate | Stateless `bind(Contract::class, Factory::class)` lines; the only `CurrentWorkspace` resolution remains the unrelated Pexels closure. Factories construct with blank config and no request singleton; `ProviderClientContractTest` forgets the singleton and resolves both on a worker. | closed |
| T-2-04 | Tampering | Action constructor defaults / direct call sites | medium | mitigate | Concrete factory defaults (`new PostsyncerClientFactory` / `new SocialreinsClientFactory`) keep `new PublishPostAction(new PostPublishPlanner(...))` call sites working; contract-fake suites assert real `handle()` outcomes with no `CurrentWorkspace`. | closed |
| T-2-05 | Tampering | PublishState path-aware guard + checkpoint | high | mitigate | `saveProgressForRun()` does one `DB::transaction` + `lockForUpdate()` for both branches; Post-only lease/claim checks, Video writes only `publish_progress`; run tokens compared with `hash_equals` on the exact string. `PublishStateTest` covers both shapes, stale token/lease and the no-lease video case. | closed |
| T-2-06 | Information Disclosure / Tampering | Recorder emission from PublishState | medium | mitigate | `recordCheckpointEvent()` payload carries group/completed/phase only; every call site sits after the checkpoint transaction returns; `PublishEventData::toArray()` whitelist excludes keys/tokens/bodies and changed clients contain no `Log::` calls. `PublishStateTest` proves the event survives a forced rollback. | closed |
| T-2-07 | Tampering | Staged fail-closed plan-hash check (single-home) | high | mitigate | The staged comparison in PublishState was replaced by a single delegation `PlanReconciler::reconcileStoredPlan()`; no `$progress['plan_hash']` comparison remains in PublishState. Named fail-closed + golden plan-drift tests green. | closed |
| T-2-08 | Tampering | Fail-closed plan-hash check single-owner relocation | high | mitigate | All comparisons (`planHashMatches`, `planHashesMatch`, `planGroupsMatch`, `reconcileStoredPlan`, `assertPlanUnchanged`) live solely in `PlanReconciler`; Actions call the helpers only and keep no raw comparison; codebase grep confirms one implementation home. | closed |
| T-2-09 | Tampering | PlanReconciler canonicalJson / groupKey / plan hash | high | mitigate | Moved verbatim: recursive `ksort` in `canonicalValue`, `hash('sha256', ...)`, and `stableMediaUrl` transient-signed-param stripping unchanged. Golden plan-drift + fail-closed invariant tests pin byte-identical output. | closed |
| T-2-10 | Tampering | MediaResolution signed URLs / uncertainty path | medium | mitigate | `MediaResolution` delegates to the existing `MediaUrlResolver`; no reimplementation, no retry, no automatic uncertain resolution. `MediaResolutionTest` asserts signed URLs and `state='uncertain'` identical to the monolith. | closed |
| T-2-SC | Tampering | package-manager installs | high | mitigate | No npm/pip/cargo/composer installs in Phase 2 (`02-RESEARCH.md` Package Legitimacy Audit: none); `git diff 053f2d6..HEAD` shows no manifest/lockfile change. Any future install must pass the legitimacy gate and a blocking human checkpoint for `[ASSUMED]`/`[SUS]` entries. | closed |

*Status: open · closed · open — below high threshold (non-blocking)*
*Severity: critical > high > medium > low — only open threats at or above workflow.security_block_on count toward threats_open*
*Disposition: mitigate (implementation required) · accept (documented risk) · transfer (third-party)*

---

## Accepted Risks Log

None. All eleven phase threats were disposed as `mitigate` and verified closed; no `accept` or `transfer` dispositions exist in the phase register.

---

## Security Audit Trail

| Audit Date | Threats Total | Closed | Open | Run By |
|------------|---------------|--------|------|--------|
| 2026-11-30 | 11 | 11 | 0 | gsd-security-auditor (inline auditor role; single-writer contract — orchestrator persists this file) |

*Verification: all five PLAN.md `<threat_model>` blocks (T-2-01 … T-2-10 plus the phase-wide T-2-SC),
all SUMMARY `## Threat Flags` sections (none), and implementation grep/read checks at ASVS L1
(`block_on: high`). Confirmed in code: duplicate-delivery guard preserved; fail-closed plan-hash
check has exactly one owner (PlanReconciler) with no duplicate in PublishState or either Action;
run-token `hash_equals` preserved; workspace/config derived from the publishable, never
`CurrentWorkspace`, on workers; recorder emission after transactions; payloads carry no credentials;
`DB::transaction` + `lockForUpdate()` preserved on both checkpoint paths.*

---

## Sign-Off

- [x] All threats have a disposition (mitigate / accept / transfer)
- [x] Accepted risks documented (none for this phase)
- [x] `threats_open: 0` confirmed (11/11 threats closed, no open threats at or above `block_on: high`)
- [x] `status: verified` set in frontmatter
- [x] Unregistered threat flags: none

**Approval:** SECURED — verified 2026-11-30. Every declared mitigation is present in the cited
implementation file and no new attack surface was flagged during execution.
