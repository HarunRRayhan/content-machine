---
phase: 01-publish-observability-monitoring
verified: 2026-11-29T08:33:49Z
status: gaps_found
score: 8/13 must-haves verified
covered_files: [".env.example", ".planning/phases/01-publish-observability-monitoring/01-01-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-01-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-02-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-02-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-03-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-03-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-04-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-04-SUMMARY.md", ".planning/phases/01-publish-observability-monitoring/01-05-PLAN.md", ".planning/phases/01-publish-observability-monitoring/01-05-SUMMARY.md", "app/Actions/Observability/BuildPublishObservabilityAction.php", "app/Actions/Observability/SendPublishWatchdogAlertAction.php", "app/Actions/Postsyncer/PublishPostAction.php", "app/Actions/Postsyncer/PublishVideoAction.php", "app/Actions/Socialreins/PublishToSocialreinsAction.php", "app/Console/Commands/PrunePublishEventsCommand.php", "app/Console/Commands/PublishWatchdogCommand.php", "app/Contracts/PublishErrorContext.php", "app/Data/Observability/PublishEventData.php", "app/Http/Controllers/DashboardController.php", "app/Http/Controllers/ObservabilityController.php", "app/Http/Requests/ObservabilityPeriodRequest.php", "app/Jobs/PublishPostJob.php", "app/Jobs/PublishSocialreinsJob.php", "app/Jobs/PublishVideoJob.php", "app/Models/PublishEvent.php", "app/Providers/AppServiceProvider.php", "app/Support/Observability/PublishEventRecorder.php", "app/Support/Observability/SentryPublishErrorContext.php", "app/Support/Postsyncer/PostsyncerClient.php", "app/Support/Socialreins/SocialreinsClient.php", "bootstrap/app.php", "composer.json", "composer.lock", "config/logging.php", "config/observability.php", "config/sentry.php", "database/migrations/2026_11_22_000001_create_publish_events_table.php", "resources/css/studio.css", "resources/js/components/app-sidebar.tsx", "resources/js/pages/dashboard/home.tsx", "resources/js/pages/observability/index.tsx", "routes/console.php", "routes/dashboard.php", "tests/Concerns/FakesPublishChannel.php", "tests/Feature/Console/PrunePublishEventsCommandTest.php", "tests/Feature/Console/PublishWatchdogCommandTest.php", "tests/Feature/DashboardTest.php", "tests/Feature/ObservabilityPageTest.php", "tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php", "tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php", "tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php", "tests/Unit/Actions/Socialreins/PublishToSocialreinsInstrumentationTest.php", "tests/Unit/Jobs/PublishPostJobTest.php", "tests/Unit/Jobs/PublishVideoJobTest.php", "tests/Unit/Support/Observability/PublishErrorContextTest.php", "tests/Unit/Support/Observability/PublishEventRecorderTest.php", "tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php", "tests/Unit/Support/Socialreins/SocialreinsClientInstrumentationTest.php"]
covered_digest: "v4:sha256:e760f775724a3ff56bb6d98ec7882e2c84b289298c9a9bd77a5be0bb7ef1978a"
behavior_unverified: 1
overrides_applied: 0
gaps:
  - truth: "Failed load renders the inline alert with documented error copy plus a Retry control; the page shell and period selector still render (plan 01-05 UI truth)"
    status: failed
    reason: "The period switch wires only Inertia onError, which the SDK invokes only for non-empty validation-error props. This read path has no validation props, so HTTP 4xx/5xx (onHttpException) and network failures (onNetworkError) never set loadFailed — the documented 'Could not load publish metrics.' alert and Retry are unreachable for the failure they were built for. Confirmed against installed @inertiajs/core dispatch (01-REVIEW.md WR-01, UI-REVIEW Pillar 6)."
    artifacts:
      - path: "resources/js/pages/observability/index.tsx"
        issue: "router.get() at lines 93-110 supplies only onError (104-107); no onHttpException/onNetworkError handlers feed setLoadFailed(true). The alert at 145-163 is therefore dead for aggregate-load failures."
    missing:
      - "Add onHttpException (return false to suppress the generic dialog) and onNetworkError callbacks to the router.get() options, both clearing reloading and setting loadFailed(true)."
      - "Add a behavioral test (or browser UAT) that forces a 500/network failure and asserts the inline alert + Retry render."
  - truth: "A publish job that exhausted all retries (publish_state = failed with a terminal finalize(failed) event) triggers alert condition 2 (plan 01-03 truth); roadmap SC 3: success rate per period with failure counts alongside"
    status: failed
    reason: "A retryable failure is recorded as a retry event and rethrown; the action's finalize(failed) twin is reached only by deterministic/uncertain terminal failures. On the last allowed try the job's failed() hook sets publish_state=failed and report()s but emits no publish event at all. Retry-exhausted publishes therefore have no finalize(failed): they are absent from BuildPublishObservabilityAction's attempts/failed buckets and cannot match the watchdog's exhausted condition. The instrumentation test explicitly asserts assertNotContains('finalize', ...) on the retryable path, so the suite passes while encoding the gap (01-REVIEW.md WR-03)."
    artifacts:
      - path: "app/Actions/Postsyncer/PublishPostAction.php"
        issue: "Catch block lines 365-419: lines 383-389 record retry and rethrow for retryable exceptions without recording finalize(failed); finalize(failed) at 409-418 is unreachable on that path."
      - path: "app/Jobs/PublishPostJob.php"
        issue: "failed() at lines 102-189 sets publish_state=failed and report()s the exception but records no PublishEventData::finalize(outcome: 'failed')."
      - path: "app/Actions/Observability/BuildPublishObservabilityAction.php"
        issue: "newestFinalizeOutcomes() (96-108) counts only finalize rows, so retry-exhausted items never enter the success-rate denominator."
    missing:
      - "Emit a terminal finalize(failed) when the job is truly exhausted (e.g. in PublishPostJob::failed() after its transaction commits, guarded by run ownership), or carry a terminal-attempt flag into the action's catch."
      - "Add a test that drives a retryable failure through all tries and asserts a finalize(failed) row, a nonzero failed count on the dashboard, and an exhausted watchdog alert."
  - truth: "A publish stuck in queued/running past its lease window is detected and alerts the operator automatically — no silent stuck posts (roadmap SC 2)"
    status: partial
    reason: "Core detection, three conditions, two-layer dedup and no-bot fallback are implemented and tested. However alertFor() consumes the Cache::add daily dedup key before resolving workspace/owner; if an item has no workspace or team owner at first detection, the key is claimed, no alert is sent, and all later same-day runs are suppressed. The condition goes unreported for the rest of the day (01-REVIEW.md WR-02)."
    artifacts:
      - path: "app/Console/Commands/PublishWatchdogCommand.php"
        issue: "alertFor() lines 285-311: Cache::add at 299 precedes workspace/owner resolution at 303-307 and the early return at 306-308."
    missing:
      - "Resolve workspace and owner first and return early before calling Cache::add; only then claim the dedup key and dispatch."
  - truth: "The dashboard shows publish success rate per period with failure and retry/lease-expiry counts alongside (roadmap SC 3)"
    status: partial
    reason: "The aggregate logic, content-item denominator, period windows, exact retry/lease counts and workspace isolation are correct and tested. The 'failures alongside' figure is incomplete solely because retry-exhausted publishes never emit finalize(failed) (root cause shared with gap 2)."
    artifacts:
      - path: "app/Actions/Observability/BuildPublishObservabilityAction.php"
        issue: "Depends exclusively on finalize events (lines 96-108); no fallback path counts failed publishes that ended via job exhaustion."
    missing:
      - "Covered by the terminal finalize(failed) fix in gap 2; no independent dashboard change required."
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
    expected: "Rendered page matches 01-UI-SPEC.md; no off-scale typography/spacing visually breaks the declared scale."
    why_human: "Rendered appearance and interaction feel require a browser; the 01-UI-REVIEW was code-only (no dev server) and scored 16/24 with warnings on off-scale sizes (11/13.5/15px) and spacing (2/6/10/12/18/20/26px)."
---

# Phase 01: Publish Observability & Monitoring Verification Report

**Phase Goal:** Every publish outcome on PostSyncer/SocialReins is visible, measurable, and alertable — the publish success rate is a number you can read, not a forensics project
**Verified:** 2026-11-29T08:33:49Z
**Status:** gaps_found
**Re-verification:** No — initial verification (no prior VERIFICATION.md)

## Goal Achievement

All five plans' declared artifacts exist, are substantive, and are wired end-to-end. `verify.artifacts` passed 34/34 declared artifacts across the five plans. The `verify.key-links` CLI returned false negatives on 15 of 19 links because its heuristic looks for literal target file paths in source; manual tracing confirmed every key link is genuinely wired (class imports + calls, route → controller → action → model, Inertia partial reload, Sentry contract binding). Decision coverage: 19/19 CONTEXT.md decisions honored. No disabled/skipped tests, debt markers, or stubs in the modified files.

The goal is nevertheless **not fully achieved**: three open code-review findings (WR-01, WR-02, WR-03) fail or partially fail must-have truths, and OBS-04 end-to-end delivery was deferred by the user.

### Observable Truths

13 consolidated truths (4 non-negotiable roadmap success criteria + 9 deduplicated plan-contract truths).

| # | Truth | Status | Evidence |
| - | ----- | ------ | -------- |
| 1 | Recorder is the single seam: one call emits a JSON line on the `publish` channel and a best-effort DB row with explicit workspace_id; DB failure swallowed; calls sit outside publish transactions | ✓ VERIFIED | `PublishEventRecorder.php:41-66`; `config/logging.php:117-129`; recorder tests + D07 filter green (51-test scope, 424 assertions, exit 0) |
| 2 | Post/video/SocialReins paths and both provider clients emit claim/checkpoint/retry/finalize/provider_http with full correlation; payload whitelist excludes secrets | ✓ VERIFIED | Instrumentation in all four actions + two clients; `PublishEventData.php` named constructors; whitelist assertions in instrumentation tests; single-seam grep clean |
| 3 | Publish behavior provably unchanged by instrumentation | ✓ VERIFIED | Pre-existing PublishPostAction/PublishPostJob/video/SocialReins suites green; full Pest summary reports only the 3 documented Windows-platform failures |
| 4 | **SC1:** Failed/partial publish diagnosable from structured logs alone | ✓ VERIFIED | Correlation ids (job/content/operation/run/stage/duration) on every event row and JSON line; lease-expiry and retry payloads queryable |
| 5 | **SC2:** Stuck publish detected and operator alerted automatically — no silent stuck posts | ⚠️ UNCERTAIN (partial) | Watchdog detects stuck posts/videos, exhausted, lease-loop with dedup + no-bot fallback (9 tests green). WR-02: dedup key consumed before owner resolution can suppress a condition for a day |
| 6 | Retry-exhausted publishes emit terminal finalize(failed) and trigger exhausted alert | ✗ FAILED | `PublishPostAction.php:383-389` records retry + rethrows with no finalize; `PublishPostJob.php:102-189` failed() emits no event; test asserts no finalize on that path |
| 7 | **SC3:** Success rate per period with failure and retry/lease-expiry counts alongside | ⚠️ UNCERTAIN (partial) | Aggregate logic correct and tested (75% rate, dedup, boundaries, isolation). Failures bucket omits retry-exhausted publishes (root cause: truth 6) |
| 8 | Failed metrics load renders inline alert with exact copy + Retry | ✗ FAILED | `index.tsx:93-110` wires only `onError`; HTTP/network failures bypass it (Inertia core dispatch), so alert at 145-163 is unreachable |
| 9 | Zero-attempt em dash, empty states, 20-cap, period selector dim, pills, sidebar, home card | ✓ VERIFIED (code-level) | `BuildPublishObservabilityAction.php`, `index.tsx`, `home.tsx`, `app-sidebar.tsx`, `studio.css`; 6 ObservabilityPage + 2 Dashboard feature tests green; visual pass routed to human |
| 10 | **SC4 (code):** Sentry installed, contract-bound context attached at recorder seam, inert without DSN | ✓ VERIFIED | `bootstrap/app.php:65`, `AppServiceProvider.php:46`, `SentryPublishErrorContext.php:31-42`, empty `SENTRY_LARAVEL_DSN` in `.env.example`; PublishErrorContext tests green |
| 11 | **SC4 (behavior):** Publish-path exceptions actually reach Sentry SaaS with context | ⚠️ PRESENT_BEHAVIOR_UNVERIFIED | Code wired + contract-tested but end-to-end delivery deferred by user (no DSN); no test or command exercises real delivery — see human verification |
| 12 | OBS-05: retry and lease-expiry counts are exact integers per period | ✓ VERIFIED | `signalCounts()` SQL filter at `BuildPublishObservabilityAction.php:117-129`; boundary + isolation tests green |
| 13 | 90-day prune strict boundary, dry-run, and scheduler entries | ✓ VERIFIED | `PrunePublishEventsCommand.php:31-77`; `routes/console.php`; 3 prune tests green; schedule:list evidence in SUMMARY |

**Score:** 8/13 truths verified (1 present + behavior-unverified; 2 failed; 2 partial)

### Deferred Items

No roadmap gap was deferred to a later phase. Later phases (2–11) cover publish decomposition, throughput, guardrails, API, automation and content generation — none addresses the observability error-state reachability or terminal-event completeness found here. OBS-04 end-to-end is a user-deferred checkpoint within this phase, recorded under Human Verification (not a future-phase deferral).

### Advisory (New Scope, Unevidenced)

Not applicable — initial verification mode (no prior VERIFICATION.md / re-verification contract). Inline review findings are recorded under Anti-Patterns and Gaps below.

### Required Artifacts

`verify.artifacts` result across all five plans: **34/34 passed** (01-01: 7/7, 01-02: 7/7, 01-03: 5/5, 01-04: 7/7, 01-05: 8/8). Representative status below; every artifact exists with substantive content and an in-scope wiring site.

| Artifact | Expected | Status | Details |
| -------- | -------- | ------ | ------- |
| `database/migrations/2026_11_22_000001_create_publish_events_table.php` | Append-only publish_events table with both indexes, no updated_at | ✓ VERIFIED | Migration shape matches contract; recorder writes after commit |
| `app/Support/Observability/PublishEventRecorder.php` | Single seam: log first, attach + DB best-effort | ✓ VERIFIED | Lines 41-66; swallow tests green |
| `app/Data/Observability/PublishEventData.php` | readonly DTO with 5 named constructors + toArray whitelist | ✓ VERIFIED | Lines 14-198; payload whitelist tests green |
| `app/Models/PublishEvent.php` | Append-only model, payload cast, BelongsToWorkspace scope | ✓ VERIFIED | `UPDATED_AT = null`, explicit workspace_id write |
| `config/logging.php` | `publish` channel → stderr, JsonFormatter, LOG_PUBLISH_LEVEL | ✓ VERIFIED | Lines 117-129 |
| `app/Console/Commands/PublishWatchdogCommand.php` | Three detection conditions, dedup, alert dispatch | ✓ VERIFIED | Lines 45-342; 9 feature tests green |
| `app/Actions/Observability/SendPublishWatchdogAlertAction.php` | Telegram outbox wrapper + no-bot fallback | ✓ VERIFIED | Wired to QueueTelegramNotificationAction |
| `app/Console/Commands/PrunePublishEventsCommand.php` | Strict cutoff, bounded deletes, dry-run | ✓ VERIFIED | Lines 31-77 |
| `config/sentry.php` + `bootstrap/app.php` + `AppServiceProvider.php` | SDK installed, one bootstrap hook, contract binding | ✓ VERIFIED | PII off, tracing 0, DSN empty by default |
| `app/Actions/Observability/BuildPublishObservabilityAction.php` | Live SQL aggregates, content-item denominator | ✓ VERIFIED | Lines 54-214; 7 unit tests green |
| `resources/js/pages/observability/index.tsx` | Full UI-SPEC page contract | ⚠️ ORPHANED alert state | Page renders; error alert unreachable (gap 1) |
| `resources/js/pages/dashboard/home.tsx` | Publish health card first in grid | ✓ VERIFIED | Links to observability, 7-day figures |

### Key Link Verification

The GSD CLI reported 15/19 links as unverified on a literal-path heuristic (false negatives — e.g. `Log::channel('publish')` present but `config/logging.php` not textually imported in source). Manual wiring trace resolved all 19:

| From | To | Via | Status | Details |
| ---- | -- | --- | ------ | ------- |
| PublishEventRecorder | config/logging.php publish channel | `Log::channel('publish')->info` | ✓ WIRED | Recorder line 43; channel config lines 117-129 |
| PublishEventRecorder | PublishEvent model | `PublishEvent::create([...])` in try/catch | ✓ WIRED | Recorder lines 56-65 |
| PublishPostAction | PublishEventRecorder | constructor injection + record() after transactions | ✓ WIRED | Action lines 107, 350, 409, 466, 495 |
| PublishPostJob | PublishPostAction | job uuid/attempt passed to handle() | ✓ WIRED | Job lines 215-232 |
| PostsyncerClient / SocialreinsClient | PublishEventData::providerHttp | recorder emit guard + providerHttp call | ✓ WIRED | Client lines 727 / 237 |
| PublishSocialreinsJob | PublishToSocialreinsAction | `$this->job?->uuid()` passed to handle() | ✓ WIRED | Job lines 54-67 |
| PublishVideoAction | PublishEventRecorder | constructor injection + full stage vocabulary | ✓ WIRED | Action lines 31, 73, 341, 392 |
| PublishWatchdogCommand | config/observability.php | `config()` window/threshold reads | ✓ WIRED | Lines 242-243, 337-340 (CLI verified true) |
| PublishWatchdogCommand | SendPublishWatchdogAlertAction | `alertFor()` on atomic cache miss | ✓ WIRED | Lines 285-311 (ordering defect: gap 3) |
| SendPublishWatchdogAlertAction | QueueTelegramNotificationAction | CreateTelegramNotificationData + catch fallback | ✓ WIRED | Action lines 5-7, 30, 42-57 |
| PrunePublishEventsCommand | PublishEvent | chunked Eloquent `created_at < cutoff` delete | ✓ WIRED | Lines 57-77 |
| bootstrap/app.php | sentry/sentry-laravel | `Integration::handles($exceptions)` | ✓ WIRED | Line 65 |
| PublishEventRecorder | PublishErrorContext | `attach($event)` in try/catch | ✓ WIRED | Lines 50-54 |
| AppServiceProvider | SentryPublishErrorContext | interface binding | ✓ WIRED | Line 46 |
| routes/dashboard.php | ObservabilityController | route in dashboard middleware group | ✓ WIRED | Lines 22-25 |
| ObservabilityController | BuildPublishObservabilityAction | method injection + `->handle()` | ✓ WIRED | Lines 16-27 |
| BuildPublishObservabilityAction | PublishEvent | workspace-scoped SQL aggregates | ✓ WIRED | Lines 96-147 |
| observability/index.tsx | ObservabilityController | Inertia `router.get` partial reload `only: ['metrics']` | ✓ WIRED | Lines 93-110 |
| dashboard/home.tsx | observability page | header + tiles link to `observabilityIndex()` | ✓ WIRED | Lines 95-140 |

### Data-Flow Trace (Level 4)

| Artifact | Data Variable | Source | Produces Real Data | Status |
| -------- | ------------- | ------ | ------------------ | ------ |
| PublishEventRecorder | `$event` → row + log line | PublishEventData from live publish actions/clients | Yes — DB rows asserted in tests | ✓ FLOWING |
| BuildPublishObservabilityAction | attempts/succeeded/failed/retries/lease_expiries/rate | live SQL over `publish_events` (no summary table) | Yes — seeded-event tests assert exact figures | ✓ FLOWING (failures bucket incomplete — gap 2) |
| ObservabilityController / index.tsx | `metrics` prop | Action output via Inertia render + partial reload | Yes | ✓ FLOWING |
| DashboardController / home.tsx | `publish_health` prop | same Action, 7-day period | Yes | ✓ FLOWING |
| PublishWatchdogCommand | stuck/exhausted/lease-loop counts | Post/Video state + PublishEvent queries | Yes — feature tests assert alerts/counts | ✓ FLOWING |

### Behavioral Spot-Checks

Targeted Pest scope (8 requirement-linked test files) against the disposable Postgres test DB:

| Behavior | Command | Result | Status |
| -------- | ------- | ------ | ------ |
| Recorder contract, instrumentation, Sentry context, watchdog, prune, aggregates, page + home props | `php -d memory_limit=4G ./vendor/bin/pest <8 files> --colors=never` | 51 tests passed, 424 assertions, exit 0 | ✓ PASS |
| Retry-exhausted publish terminal event | code trace + `test_transient_media_failure_emits_retry_event_before_rethrow` (`assertNotContains('finalize', ...)`) | no terminal finalize emitted | ✗ FAIL (gap 2) |
| Failed-load inline alert on 500/network | code trace of `router.get` options + Inertia core dispatch | only `onError` wired | ✗ FAIL (gap 1) |
| Full suite | documented 1636/1639 (3 known Windows-platform failures) | not re-run in full this pass | ? SKIP (single-scope evidence sufficient; no new regressions observed) |

No probes (no migration/tooling probe scripts declared by these plans).

### Requirements Coverage

| Requirement | Source Plan | Description | Status | Evidence |
| ----------- | ----------- | ----------- | ------ | -------- |
| OBS-01 | 01-01, 01-02 | Every publish outcome diagnosable from structured logs (job/content/operation/stage) | ✓ SATISFIED | Recorder + full stage vocabulary; retry-exhaustion lacks terminal finalize but retry events remain diagnosable |
| OBS-02 | 01-03 | Stuck publish detected + operator alert automatically | ⚠️ NEEDS HUMAN / partial | Watchdog wired + tested; WR-02 owner-ordering edge; no real Telegram outbox delivery exercised against SaaS |
| OBS-03 | 01-05 | Success rate per period with failure/retry/lease counts | ⚠️ PARTIAL | Aggregate correct; failure bucket omits retry-exhausted (gap 2); visual contract needs human |
| OBS-04 | 01-04 | Publish exceptions reach error tracker with context | ⚠️ NEEDS HUMAN | Code + contract tests green; end-to-end delivery deferred (no DSN) |
| OBS-05 | 01-01, 01-02, 01-03, 01-05 | Retry/lease-expiry counts tracked and reported | ✓ SATISFIED | Exact SQL counts + watchdog condition 3 + compact home tile; tests green |

No orphaned requirements: REQUIREMENTS.md maps exactly OBS-01…OBS-05 to Phase 1, all claimed by plans.

### Decision Coverage

All trackable CONTEXT.md decisions are honored by shipped artifacts (19/19).

### Test Quality Audit

| Test File | Linked Req | Active | Skipped | Circular | Assertion Level | Verdict |
| --------- | ---------- | ------ | ------- | -------- | --------------- | ------- |
| PublishEventRecorderTest.php | OBS-01 | 7+ | 0 | none | Behavioral (D07 swallow/rollback) | PASS |
| PublishPostActionInstrumentationTest.php | OBS-01/05 | 5 | 0 | none | Behavioral (stage order) — asserts no finalize on retryable path, encoding gap 2 | PASS with note |
| PublishWatchdogCommandTest.php | OBS-02/05 | 9 | 0 | none | Behavioral (dedup, fallback) | PASS |
| BuildPublishObservabilityActionTest.php | OBS-03/05 | 7 | 0 | none | Value-level (75% rate, boundaries, isolation) | PASS |
| ObservabilityPageTest.php / DashboardTest.php | OBS-03 | 8 | 0 | none | Value-level props | PASS |

Disabled tests on requirements: 0. Circular patterns: 0. Insufficient assertions: 1 — no test exercises retry-exhaustion terminal-event behavior; the existing retry test actively asserts its absence.

### Anti-Patterns Found

| File | Line | Pattern | Severity | Impact |
| ---- | ---- | ------- | -------- | ------ |
| `resources/js/pages/observability/index.tsx` | 93-110, 145-163 | Only `onError` wired; HTTP/network failure paths unhandled | 🛑 Blocker | Failed must-have truth — error alert unreachable (WR-01, UI-REVIEW Pillar 6) |
| `app/Actions/Postsyncer/PublishPostAction.php` | 383-389 | Retryable failure path has no terminal finalize | 🛑 Blocker | Failed must-have truth — success-rate/exhausted-alert gap (WR-03) |
| `app/Jobs/PublishPostJob.php` | 102-189 | `failed()` sets state but emits no event | 🛑 Blocker | Same root cause as above |
| `app/Console/Commands/PublishWatchdogCommand.php` | 299 vs 303-307 | Dedup key claimed before owner resolution | ⚠️ Warning | Condition can be silently suppressed for a day when owner absent (WR-02) |
| `app/Support/Observability/PublishEventRecorder.php` | 43 | `Log::channel('publish')` unguarded while class docblock promises "never fail a publish" | ℹ️ Info | Theoretical only: stderr StreamHandler will not throw; D07 tests force DB failure exclusively (IN-01) |
| `resources/css/studio.css` | 3282-3493 | Net-new off-scale font sizes (11/13.5/15px) and spacing (2/6/10/12/18/20/26px) vs declared scale | ⚠️ Warning | UI-SPEC contract deviations (code-only UI-REVIEW, 16/24) |
| `resources/js/pages/observability/index.tsx` | 126-142 | `role="tablist"`/`role="tab"` without `aria-controls`, tabpanel, arrow-key roving | ℹ️ Info | Polish only — spec required aria-selected + aria-label |

No TBD/FIXME/XXX/placeholder markers, empty implementations, or hardcoded-empty-data stubs in the modified files.

### Human Verification Required

1. **Sentry end-to-end delivery (OBS-04)**
   **Test:** Provision a Sentry org + Laravel project, set `SENTRY_LARAVEL_DSN` in Railway app env (ADR-0002 — app env, not `.secrets/`), redeploy, run `php artisan sentry:test`, trigger a deliberate publish-path exception and a real publish, then inspect the issue.
   **Expected:** Issue delivered with `workspace_id`/`publish_stage` tags and the six-id `publish` context; see `01-USER-SETUP.md`.
   **Why human:** External SaaS credential and delivery; user chose "deferred" at the 01-04 checkpoint.

2. **Visual/interaction contract**
   **Test:** Visit `/dashboard/observability` and the dashboard home; exercise Today/7/30/90, empty and seeded states, dark mode, and card flow.
   **Expected:** Exact UI-SPEC copy, 60% dim on partial reload without skeleton, green/red stacked bar, em dash on zero attempts, correct pills/truncation, dark-mode contrast, Publish health first.
   **Why human:** Rendered appearance and interaction feel; UI-REVIEW was code-only and flagged off-scale typography/spacing.

### Gaps Summary

Goal achievement is blocked by three open review findings, all verified against source (not accepted from SUMMARY):

1. **WR-01 (failed truth)** — the observability error state is dead code for real HTTP/network failures because only Inertia's validation-only `onError` is wired. Fix: add `onHttpException`/`onNetworkError` handlers.

2. **WR-03 (failed truth, two roadmap SCs affected)** — retry-exhausted post publishes never emit `finalize(failed)`, so they are excluded from the success-rate denominator/failure bucket and from the watchdog's exhausted condition. The existing test suite encodes this by asserting no finalize on the retryable path. Fix: terminal finalize at job exhaustion + a test covering all tries.

3. **WR-02 (partial truth)** — the watchdog claims its daily dedup key before confirming a workspace/owner, so a stuck item can be suppressed for a day. Fix: resolve recipient first.

IN-01 (unguarded log call) and the UI-REVIEW typography/spacing/aria findings are recorded as Info/Warning and do not independently change status. All declared artifacts exist, are substantive, wired, and backed by 51 passing targeted tests; the gap is in three specific behavior paths, not missing scaffolding.

---

_Verified: 2026-11-29T08:33:49Z_
_Verifier: the agent (gsd-verifier)_
