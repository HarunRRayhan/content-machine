---
phase: 01-publish-observability-monitoring
verified: 2026-11-29T10:36:01Z
status: human_needed
score: 12/13 must-haves verified
covered_files: [".planning/phases/01-publish-observability-monitoring/01-01-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-01-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-02-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-02-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-03-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-03-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-04-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-04-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-05-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-05-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-06-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-06-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-07-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-07-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-08-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-08-SUMMARY.md", "app/Console/Commands/PublishWatchdogCommand.php", "app/Jobs/PublishPostJob.php", "resources/js/pages/observability/index.tsx", "resources/js/pages/observability/reload-options.test.mjs", "resources/js/pages/observability/reload-options.ts", "tests/Feature/Console/PublishWatchdogCommandTest.php", "tests/Feature/PublishExhaustionObservabilityTest.php", "tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php", "tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php", "tests/Unit/Jobs/PublishPostJobTest.php"]
covered_digest: "v4:sha256:1c9857d45348612e9b4d55c41c354ef9685c238a05f42e0b85be3ee7db2f5aaa"
behavior_unverified: 1
overrides_applied: 0
re_verification:
  previous_status: gaps_found
  previous_score: 8/13
  gaps_closed:
    - "WR-01: failed metrics load now renders the inline alert + Retry — all three Inertia failure channels converge on setLoadFailed(true) in reload-options.ts; 6/6 node:test cases green including the HTTP/network transitions and page-consumption check"
    - "WR-02: watchdog resolves workspace/owner before claiming the day key — alertFor() early-returns on no owner before Cache::add; both named owner-ordering regression tests green"
    - "WR-03: retry-exhausted publishes emit exactly one post-commit terminal finalize(failed) with an ownership guard — PublishPostJob::failed() emits after the transaction commits; terminal row, failed bucket and exhausted outbox alert proven end to end (7 named Pest tests green)"
    - "SC3 failure-count completeness: retry-exhausted publishes now enter newestFinalizeOutcomes() so the dashboard failure bucket and success-rate denominator are complete — closed by the WR-03 terminal event"
  gaps_remaining: []
  regressions: []
behavior_unverified_items:
  - truth: "Publish-path exceptions reach an error-tracking service with workspace and content context attached (roadmap SC 4 / OBS-04)"
    test: "Provision a Sentry project, set SENTRY_LARAVEL_DSN in the app env, redeploy, run php artisan sentry:test, trigger a deliberate publish-path exception in staging, then run a real publish and inspect the issue's workspace_id/publish_stage tags and publish context."
    expected: "A Sentry issue appears with both searchable tags and the six-id publish context; the SDK remains inert while the DSN is unset."
    why_human: "The code path is present, contract-tested and inert-by-design, but end-to-end delivery requires an external SaaS credential that the user explicitly deferred (plan 01-04 Task 3). No test or local command can prove delivery without the DSN."
human_verification:
  - test: "Provision Sentry (org + Laravel project), set SENTRY_LARAVEL_DSN in Railway app env per ADR-0002, redeploy, run `php artisan sentry:test`, trigger a publish-path probe exception and one real publish, and confirm the issue carries workspace_id/publish_stage tags plus the publish context."
    expected: "A Sentry issue is delivered with the workspace and content/job/operation/run identifiers; see 01-USER-SETUP.md for the exact steps and the documented per-queue capture fallback."
    why_human: "External service provisioning and delivery cannot be verified programmatically; user chose 'deferred' at the 01-04 checkpoint, so OBS-04 end-to-end remains open."
  - test: "Visual/interaction pass on /dashboard/observability and the dashboard home Publish health card (UI-SPEC D7): exact copy, 60%-opacity partial reload on period switch, stacked bar proportions, semantic pills, one-line ellipsis truncation, zero-attempt em dash, dark-mode contrast, and 4-across card flow."
    expected: "Rendered page matches 01-UI-SPEC.md; no off-scale typography/spacing visually breaks the declared scale. After the gap fix, forcing a 500 or network failure on a period switch must show the inline 'Could not load publish metrics.' alert with a working Retry control instead of a silent page."
    why_human: "Rendered appearance and interaction feel require a browser; the 01-UI-REVIEW was code-only (no dev server) and scored 17/24 with non-blocking advisories on off-scale sizes/spacing."
---

# Phase 01: Publish Observability & Monitoring Verification Report

**Phase Goal:** Every publish outcome on PostSyncer/SocialReins is visible, measurable, and alertable — the publish success rate is a number you can read, not a forensics project
**Verified:** 2026-11-29T10:36:01Z
**Status:** human_needed
**Re-verification:** Yes — after gap-closure wave (previous status `gaps_found`, 8/13)

## Goal Achievement

All four previously failed/partial must-haves are now implemented in code and proven by behavioral tests. This pass re-read the source (not SUMMARY/review dispositions) for each fix, re-ran the named regression tests, and did a quick existence/sanity regression check on the eight previously-passed truths. The phase goal is achieved at the code-and-automated-test level; two human-only checks remain (external Sentry delivery, rendered UI), so overall status is `human_needed` per the status decision tree.

### Observable Truths

13 consolidated truths carried forward verbatim from the prior VERIFICATION.md (4 roadmap success criteria + 9 plan-contract truths).

| # | Truth | Status | Evidence |
| - | ----- | ------ | -------- |
| 1 | Recorder is the single seam: one log line + best-effort DB row with explicit workspace_id; DB failure swallowed | ✓ VERIFIED (regression check) | `PublishEventRecorder.php:41-66` unchanged; file present, substantive, CLI artifact check green |
| 2 | Post/video/SocialReins paths + both clients emit claim/checkpoint/retry/finalize/provider_http with correlation; whitelist excludes secrets | ✓ VERIFIED (regression check) | Instrumentation files unchanged; artifact checks 14/14 across plans 01-01/01-02 |
| 3 | Publish behavior provably unchanged by instrumentation | ✓ VERIFIED (regression check) | No publish-action behavior files modified in the gap-closure wave; instrumentation test file present and passing in named run |
| 4 | **SC1:** Failed/partial publish diagnosable from structured logs alone | ✓ VERIFIED (regression check) | Correlation ids unchanged; WR-03 adds one more correlated terminal row |
| 5 | **SC2:** Stuck publish detected and operator alerted automatically — no silent stuck posts | ✓ VERIFIED (was partial — WR-02 closed) | `PublishWatchdogCommand.php:290-312` resolves `$workspace`/`$owner` and early-returns at 295-297 **before** `Cache::add` at 308; `test_alert_for_does_not_claim_the_day_key_when_no_owner_can_be_resolved` + `test_alert_for_claims_once_and_dispatches_when_owner_is_present` green |
| 6 | Retry-exhausted publishes emit terminal finalize(failed) and trigger exhausted alert | ✓ VERIFIED (was failed — WR-03 closed) | `PublishPostJob.php:105-223` transaction with ownership guards captures `$terminalContext` only on owned path; `recordTerminalFailure()` at 277-300 emits post-commit, dedup-guarded `finalize(outcome: 'failed')`; `test_failed_job_emits_one_finalize_failed_event_after_commit`, stale/no-lease negative controls green |
| 7 | **SC3:** Success rate per period with failure and retry/lease-expiry counts alongside | ✓ VERIFIED (was partial — WR-03 closed) | `BuildPublishObservabilityAction.php:92-109` counts newest finalize rows incl. the new terminal row; e2e asserts attempts=1/failed=1/rate=0 from the terminal row; `test_a_retry_exhausted_publish_counts_as_one_failed_attempt` green |
| 8 | Failed metrics load renders inline alert with exact copy + Retry | ✓ VERIFIED (was failed — WR-01 closed) | `index.tsx:94-102,137-155` wires `buildPeriodReloadOptions` and renders `loadFailed` alert; `reload-options.ts:41-54` wires onError/onHttpException (returns false)/onNetworkError all to `setLoadFailed(true)`; 6/6 `node:test` cases green |
| 9 | Zero-attempt em dash, empty states, 20-cap, period selector dim, pills, sidebar, home card | ✓ VERIFIED (code-level) | Files unchanged; 6 ObservabilityPage + 2 Dashboard feature tests remain; visual pass still routed to human |
| 10 | **SC4 (code):** Sentry installed, contract-bound context at recorder seam, inert without DSN | ✓ VERIFIED (regression check) | Bootstrap/provider/contract files unchanged; artifact checks 7/7 for plan 01-04 |
| 11 | **SC4 (behavior):** Publish-path exceptions actually reach Sentry SaaS with context | ⚠️ PRESENT_BEHAVIOR_UNVERIFIED | Code wired + contract-tested but end-to-end delivery deferred by user (no DSN); no test exercises real SaaS delivery — see Human Verification and `behavior_unverified_items` |
| 12 | OBS-05: retry and lease-expiry counts are exact integers per period | ✓ VERIFIED (regression check) | `signalCounts()` at `BuildPublishObservabilityAction.php:117-129` unchanged; boundary + isolation tests present |
| 13 | 90-day prune strict boundary, dry-run, scheduler entries | ✓ VERIFIED (regression check) | `PrunePublishEventsCommand.php` + `routes/console.php` unchanged; artifact check 5/5 for plan 01-03 |

**Score:** 12/13 truths verified (1 present + behavior-unverified; 0 failed; 0 partial)

### Deferred Items

None. No previously failed truth was deferred to a later phase; all four gap entries were closed in this phase's 01-06/01-07/01-08 plans. OBS-04 end-to-end remains a user-deferred checkpoint recorded under Human Verification, not a future-phase deferral.

### Advisory (New Scope, Unevidenced)

None. No new-scope blocker was raised on this re-verification pass. The two carried-forward Info findings (IN-01 unguarded log call, IN-02 unused `url` arg) are non-blocking and recorded under Anti-Patterns. The one potentially concerning finding, IN-03 (`where('run_token', null)`), was **disproved by deterministic evidence** (see below) and is not a gap.

### Required Artifacts

`verify.artifacts` across all **eight** plans: **44/44 passed** (01-01: 7/7, 01-02: 7/7, 01-03: 5/5, 01-04: 7/7, 01-05: 8/8, 01-06: 3/3, 01-07: 2/2, 01-08: 5/5). Every artifact exists with substantive content and no `issues`.

| Artifact | Expected | Status | Details |
| -------- | -------- | ------ | ------- |
| `resources/js/pages/observability/reload-options.ts` (new) | All three failure channels → `loadFailed` | ✓ VERIFIED | 56 lines; pure helper, no Inertia type coupling; `void url` documents the dead arg (IN-02, Info) |
| `resources/js/pages/observability/reload-options.test.mjs` (new) | Behavioral proof of each channel | ✓ VERIFIED | 6 named tests, spies assert exact setter calls; reads `index.tsx` to assert page consumption |
| `app/Console/Commands/PublishWatchdogCommand.php` | Owner before dedup key | ✓ VERIFIED | 344 lines; lines 290-312 reordered, WR-02 comment documents intent |
| `app/Jobs/PublishPostJob.php` | Terminal finalize at exhaustion | ✓ VERIFIED | 333 lines; `failed()` + `recordTerminalFailure()` ownership-guarded, post-commit |
| `tests/Feature/PublishExhaustionObservabilityTest.php` (new) | Full exhaustion chain e2e | ✓ VERIFIED | 122 lines; one test asserts terminal row + failed bucket + one outbox alert |
| Previously-passed artifacts (34 across plans 01-01…01-05) | Unchanged | ✓ VERIFIED (regression check) | No files modified in the gap-closure wave except those listed above |

### Key Link Verification

`verify.key-links` reports 1/27 verified on a literal-target-path heuristic (26 false negatives — e.g. `Log::channel('publish')` does not textually import `config/logging.php`). Manual wiring trace resolves **all 27 WIRED**; the 19 links from the prior report were re-checked for regression and the 8 new gap-closure links were traced in full:

| From | To | Via | Status | Details |
| ---- | -- | --- | ------ | ------- |
| `index.tsx` | `reload-options.ts` | `import` at line 7; `buildPeriodReloadOptions(...)` call at line 100 | ✓ WIRED | Page consumes the helper — asserted by `reload-options.test.mjs` test 6 |
| `reload-options.ts` | `index.tsx` | All three callbacks call `setReloading(false)` then `setLoadFailed(true)`; `loadFailed` renders alert at 137-155 | ✓ WIRED | Behavioral tests assert exact state transitions; Retry calls `switchPeriod(metrics.period)` |
| `reload-options.test.mjs` | `reload-options.ts` | `import` at line 5; invokes each callback with spy setters | ✓ WIRED | 6/6 green |
| `PublishWatchdogCommand.php` | `Cache::add` | Owner resolved (290-297) → `Cache::add` (308) → `$alertAction->handle` (312) | ✓ WIRED | Both ordering regression tests green |
| `PublishPostJob.php` | `PublishEventRecorder` | `app(PublishEventRecorder::class)->record(PublishEventData::finalize(...))` at 290-308, only when `$recorded === true` | ✓ WIRED | Terminal event test + e2e green |
| terminal finalize row | `BuildPublishObservabilityAction` | `newestFinalizeOutcomes()` filters `stage='finalize'`, plucks `payload->>'outcome'` (96-108) | ✓ WIRED | E2E asserts failed=1, rate=0 |
| terminal finalize row | `PublishWatchdogCommand` | `newestFinalizeOutcome()` (198-211) + `exhaustedPublishes()` (182-191) | ✓ WIRED | E2E asserts exactly one `watchdog:exhausted:post:*` outbox row |
| 19 prior links (01-01…01-05) | as documented in prior VERIFICATION.md | manual trace, unchanged files | ✓ WIRED (regression check) | No wiring files modified in gap-closure wave |

### Data-Flow Trace (Level 4)

| Artifact | Data Variable | Source | Produces Real Data | Status |
| -------- | ------------- | ------ | ------------------ | ------ |
| `index.tsx` / `reload-options.ts` | `loadFailed` | Inertia onError / onHttpException / onNetworkError callbacks | Yes — three failure channels set it; alert renders from it | ✓ FLOWING |
| `PublishPostJob::recordTerminalFailure` | `$terminalContext` → finalize row | Locked, owned Post inside committed transaction | Yes — one correlated row per exhausted run | ✓ FLOWING |
| `BuildPublishObservabilityAction` | attempts/succeeded/failed/rate | Live SQL over `publish_events` finalize rows | Yes — e2e asserts 1/0/1/0 from the terminal row | ✓ FLOWING |
| `PublishWatchdogCommand` | exhausted count + outbox alert | `publish_events` newest finalize + Telegram outbox | Yes — e2e asserts exactly one alert | ✓ FLOWING |

### Behavioral Spot-Checks

| Behavior | Command | Result | Status |
| -------- | ------- | ------ | ------ |
| WR-01 all three failure channels + page consumption | `node --test resources/js/pages/observability/reload-options.test.mjs` | 6 tests, 6 pass, 0 fail | ✓ PASS |
| WR-02 owner-ordering + WR-03 terminal chain + exhausted alert + failed bucket | `php -d memory_limit=4G ./vendor/bin/pest <4 files> --filter='<7 named tests>' --colors=never` (DB_* inline, pgsql :5544, serial) | 7 tests, 7 pass, 38 assertions | ✓ PASS |
| IN-03 dedup with NULL run_token | `php <temp>/in03-where-null-probe.php` (compiled SQL) | `select * from "publish_events" where "run_token" is null` | ✓ PASS — premise disproved |
| Decision coverage | `gsd-tools query check.decision-coverage-verify <phase> <CONTEXT>` | 19/19 honored | ✓ PASS |
| Full suite | not re-run this pass (prior evidence: 1648/1651, 3 known Windows-only platform failures) | — | ? SKIP |

No probes declared by these plans (`Step 7c` N/A).

**IN-03 assessment (requested):** The review claimed `where('run_token', null)` never matches, risking a double-emit for legacy no-token jobs. Verified against the installed framework: `Illuminate\Database\Query\Builder::where()` lines 951/989 convert a two-argument null value to `whereNull()`, and a compiled query through the installed Capsule/Postgres grammar produced `WHERE "run_token" is null`. NULL rows **do** match, so the idempotency guard in `recordTerminalFailure()` works on legacy jobs. This is **not** a gap and **not** a behavior-unverified invariant; it is a non-issue (the review's disposition `skipped` was correct, for the wrong stated reason).

### Probe Execution

| Probe | Command | Result | Status |
| ----- | ------- | ------ | ------ |
| — | — | — | N/A (no probe scripts declared) |

### Requirements Coverage

| Requirement | Source Plan | Description | Status | Evidence |
| ----------- | ----------- | ----------- | ------ | -------- |
| OBS-01 | 01-01, 01-02, 01-08 | Every publish outcome diagnosable from logs, incl. exhaustion | ✓ SATISFIED | Terminal finalize(failed) now correlated; named job tests green |
| OBS-02 | 01-03, 01-07, 01-08 | Stuck/exhausted publishes detected + operator alerted automatically | ✓ SATISFIED (code) | Owner-before-key ordering + end-to-end exhausted outbox alert green; real Telegram delivery remains manual-only |
| OBS-03 | 01-05, 01-06, 01-08 | Success rate per period with failure/retry/lease counts | ✓ SATISFIED (code) | Failed bucket complete; all three UI failure channels wired and tested; rendered pass remains human |
| OBS-04 | 01-04 | Publish exceptions reach error tracker with context | ⚠️ NEEDS HUMAN | Code + contract tests green; end-to-end delivery deferred (no DSN) |
| OBS-05 | 01-01, 01-02, 01-03, 01-05, 01-08 | Retry/lease-expiry counts tracked and reported | ✓ SATISFIED | Exact SQL counts + e2e failed bucket; tests green |

No orphaned requirements: REQUIREMENTS.md maps exactly OBS-01…OBS-05 to Phase 1, all claimed by plans.

### Decision Coverage

All 19 trackable CONTEXT.md decisions honored by shipped artifacts (CLI gate: `honored: 19, total: 19, blocking: false`).

### Test Quality Audit

| Test File | Linked Req | Active | Skipped | Circular | Assertion Level | Verdict |
| --------- | ---------- | ------ | ------- | -------- | --------------- | ------- |
| `reload-options.test.mjs` | OBS-03 | 6 | 0 | none | Behavioral (callback state transitions + page-consumption source check) | PASS |
| `PublishWatchdogCommandTest.php` | OBS-02 | 11 | 0 | none | Behavioral (dedup ordering negative control + dispatch) | PASS |
| `PublishPostJobTest.php` | OBS-01 | 11 | 0 | none | Behavioral (terminal event + stale/legacy negative controls) | PASS |
| `PublishExhaustionObservabilityTest.php` | OBS-01/02/03 | 1 | 0 | none | Behavioral (end-to-end chain) | PASS |
| `BuildPublishObservabilityActionTest.php` | OBS-03/05 | 8 | 0 | none | Value-level (rate, retry-exhausted as one failed, dedup) | PASS |
| `PublishPostActionInstrumentationTest.php` | OBS-01/05 | active | 0 | none | Behavioral (stage order) | PASS |

Disabled tests on requirements: 0. Circular patterns: 0. Insufficient assertions: 0 — the prior "no test exercises retry-exhaustion terminal-event behavior" weakness is closed by the new job test and the end-to-end test.

### Anti-Patterns Found

| File | Line | Pattern | Severity | Impact |
| ---- | ---- | ------- | -------- | ------ |
| `app/Support/Observability/PublishEventRecorder.php` | 43 | `Log::channel('publish')` unguarded vs docblock "never fail a publish" | ℹ️ Info | Carried forward (IN-01); stderr StreamHandler will not throw, D07 tests force DB failure only. File not modified this wave — non-blocking |
| `resources/js/pages/observability/reload-options.ts` | 28-33 | `url` parameter accepted but unused (`void url`) | ℹ️ Info | Carried forward (IN-02); documents URL construction ownership, no behavior impact |
| `app/Jobs/PublishPostJob.php` | 283 | `where('run_token', $context['runToken'])` with null token | ℹ️ Info (disproved) | IN-03 — compiled to `IS NULL`; matches legacy rows, no double-emit. Non-blocking |

No `TBD`/`FIXME`/`XXX`/`TODO`/placeholder markers, disabled tests, circular tests, or hardcoded-empty stubs in any of the 10 files modified by the gap-closure wave.

### Human Verification Required

1. **Sentry end-to-end delivery (OBS-04)** — also the outstanding `behavior_unverified_item`
   **Test:** Provision a Sentry org + Laravel project, set `SENTRY_LARAVEL_DSN` in Railway app env (ADR-0002 — app env, not `.secrets/`), redeploy, run `php artisan sentry:test`, trigger a deliberate publish-path exception and a real publish, then inspect the issue.
   **Expected:** Issue delivered with `workspace_id`/`publish_stage` tags and the six-id `publish` context; see `01-USER-SETUP.md`.
   **Why human:** External SaaS credential and delivery; user chose "deferred" at the 01-04 checkpoint. Presence + contract tests cannot prove delivery.

2. **Visual/interaction contract (UI-SPEC D7)**
   **Test:** Visit `/dashboard/observability` and the dashboard home; exercise Today/7/30/90, empty and seeded states, dark mode, card flow, and (after the gap fix) force a 500/network error on a period switch.
   **Expected:** Exact UI-SPEC copy, 60% dim on partial reload without skeleton, green/red stacked bar, em dash on zero attempts, correct pills/truncation, Publish health first — and the inline `Could not load publish metrics.` alert + Retry on failure.
   **Why human:** Rendered appearance and interaction feel require a browser; the 01-UI-REVIEW was code-only (no dev server), 17/24 with non-blocking advisories.

### Gaps Summary

No gaps remain. All three code-review blockers from the initial verification are closed and independently re-verified against source:

1. **WR-01 (was failed truth)** — three failure channels converge on the inline alert; 6/6 named node tests pass.
2. **WR-02 (was partial truth)** — recipient resolved before dedup key claim; both regression tests pass.
3. **WR-03 (was failed truth, plus SC3 partial)** — one post-commit, ownership-guarded terminal `finalize(failed)`; terminal row → failed bucket → exhausted outbox alert proven end to end; 7 named Pest tests pass.

IN-03's NULL-token concern was disproved with compiled SQL evidence and is not a gap. Overall status is `human_needed` solely because two external/rendered checks remain human-gated — not because any must-have failed.

---

_Verified: 2026-11-29T10:36:01Z_
_Verifier: the agent (gsd-verifier)_
