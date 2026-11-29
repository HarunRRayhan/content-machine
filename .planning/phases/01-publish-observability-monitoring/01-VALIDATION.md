---
phase: "1"
slug: "publish-observability-monitoring"
# status lifecycle: draft (seeded by plan-phase) → validated (set by validate-phase §6)
# audit-milestone §5.5 distinguishes NOT-VALIDATED (draft) from PARTIAL (validated + nyquist_compliant: false) (#2117)
status: validated
nyquist_compliant: true
wave_0_complete: true
created: "2026-11-22"
---

# Phase 1 — Validation Strategy

> Per-phase validation contract for feedback sampling during execution. Audited 2026-11-29
> by `/gsd-validate-phase` (State A: existing draft updated in place).

---

## Test Infrastructure

| Property | Value |
|----------|-------|
| **Framework** | Pest ^5.1 + PHPUnit (laravel plugin ^5.0), Postgres test DB required (phpunit.xml forbids SQLite overrides); frontend: tsc + eslint + vite build |
| **Config file** | `phpunit.xml` |
| **Quick run command** | `./vendor/bin/pest <touched test file>` |
| **Full suite command** | `php -d memory_limit=4G ./vendor/bin/pest` (plus `./vendor/bin/pint --test` and `./vendor/bin/phpstan analyse --memory-limit=1G` per CLAUDE.md gates) |
| **Estimated runtime** | ~90-100 seconds (full suite on this machine); <15 seconds per touched file |

**Environment (2026-11-29):** `vendor/` is installed. Tests run against a disposable
`postgres:17` container (`gsd-testing-pg`, 127.0.0.1:5544) with `DB_*` passed inline —
`.env` is never edited (CLAUDE.md). The raised memory limit is required for long suites on
this Windows host; the 3 platform-only failures (symlink x2, `proc_open(/dev/null)` x1)
remain documented in `deferred-items.md` and are covered by Linux CI.

---

## Sampling Rate

- **After every task commit:** Run `./vendor/bin/pest` on the touched suite + `./vendor/bin/pint --test`
- **After every plan wave:** Run `php -d memory_limit=4G ./vendor/bin/pest` (full) + `./vendor/bin/phpstan analyse --memory-limit=1G`
- **Before `/gsd-verify-work`:** Full suite must be green; every publish-path PR additionally waits for Harun's chat review per CLAUDE.md shipping rules
- **Max feedback latency:** ~180 seconds

---

## Per-Task Verification Map

| Task ID | Plan | Wave | Requirement | Threat Ref | Secure Behavior | Test Type | Automated Command | File Exists | Status |
|---------|------|------|-------------|------------|-----------------|-----------|-------------------|-------------|--------|
| 01-01-T1 | 01 | 1 | OBS-01 | T-01-01 / T-01-SC | Event payloads carry ids only — never API keys/tokens (V7) | unit | `./vendor/bin/pest tests/Unit/Support/Observability/PublishEventRecorderTest.php` | ✅ | ✅ green |
| 01-01-T2 | 01 | 1 | OBS-01, OBS-05 | T-01-03 | Log line always fires; event rows survive publish rollback | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php` | ✅ | ✅ green |
| 01-01-T3 | 01 | 1 | OBS-01 | T-01-03 | Recorder DB failure swallowed; D-07 no-transaction-join | unit | `./vendor/bin/pest tests/Unit/Support/Observability/PublishEventRecorderTest.php --filter=D07` | ✅ | ✅ green |
| 01-02-T1 | 02 | 2 | OBS-01 | T-01-03 | Video/SocialReins claim events with job-id correlation | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php` | ✅ | ✅ green |
| 01-02-T2 | 02 | 2 | OBS-01, OBS-05 | T-01-04 | Full stage vocabulary; payload whitelist (no body/token/key keys) | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php tests/Unit/Actions/Socialreins/PublishToSocialreinsInstrumentationTest.php` | ✅ | ✅ green |
| 01-02-T3 | 02 | 2 | OBS-01 | T-01-04 | provider_http events carry status/path/duration only; null recorder short-circuits | unit + full-suite regression | `./vendor/bin/pest` | ✅ | ✅ green |
| 01-03-T1 | 03 | 2 | OBS-02 | T-01-05 | Watchdog detects stuck posts/videos; observe-only (no state mutation) | feature | `./vendor/bin/pest tests/Feature/Console/PublishWatchdogCommandTest.php` | ✅ | ✅ green |
| 01-03-T2 | 03 | 2 | OBS-02 | T-01-05 | D-15 one-alert-per-content-per-day; no-bot fallback; threshold boundary | feature | `./vendor/bin/pest tests/Feature/Console/PublishWatchdogCommandTest.php` | ✅ | ✅ green |
| 01-03-T3 | 03 | 2 | OBS-05 | T-01-06 | Prune deletes only >90-day rows (boundary both sides); dry-run inert | feature | `./vendor/bin/pest tests/Feature/Console/PrunePublishEventsCommandTest.php` | ✅ | ✅ green |
| 01-04-T1 | 04 | 2 | OBS-04 | T-01-07 / T-01-SC | SDK locked to 4.x stable; inert without DSN; PII off | unit + boot check | `./vendor/bin/pest tests/Feature/ExampleTest.php` + `composer show sentry/sentry-laravel` | ✅ | ✅ green |
| 01-04-T2 | 04 | 2 | OBS-04 | T-01-07 | Context carries exactly the seven D-10 id fields; no PII | unit | `./vendor/bin/pest tests/Unit/Support/Observability/PublishErrorContextTest.php` | ✅ | ✅ green |
| 01-04-T3 | 04 | 2 | OBS-04 | — | Human provisioning of Sentry project/DSN | manual (checkpoint) | `php artisan sentry:test` (after DSN set) | n/a | ⬜ manual-only (deferred by user) |
| 01-05-T1 | 05 | 3 | OBS-03, OBS-05 | T-01-10 | Workspace-scoped aggregates; period validated in:today,7,30,90 (V5); D-16 denominator | unit + feature | `./vendor/bin/pest tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php tests/Feature/ObservabilityPageTest.php` | ✅ | ✅ green |
| 01-05-T2 | 05 | 3 | OBS-03 | T-01-09 | Page behind auth+verified+SetCurrentWorkspace; no cross-workspace leak | feature + frontend gates | `./vendor/bin/pest tests/Feature/ObservabilityPageTest.php` + `npm run types:check && npm run lint:check && npm run build` | ✅ | ✅ green |
| 01-05-T3 | 05 | 3 | OBS-03 | T-01-09 | Home card props workspace-scoped; em-dash null-rate path | feature + frontend gates | `./vendor/bin/pest tests/Feature/DashboardTest.php` + frontend trio | ✅ | ✅ green |
| 01-06-T1 | 06 | 4 | OBS-03 | T-01-11 | All three Inertia failure channels (`onError`, `onHttpException`, `onNetworkError`) converge on `setLoadFailed(true)`; `onHttpException` returns false to suppress the generic dialog | unit (`node:test`) | `node --test resources/js/pages/observability/reload-options.test.mjs` | ✅ | ✅ green (6/6) |
| 01-06-T2 | 06 | 4 | OBS-03 | — | Success path stays dim-only; `only:['metrics']` + preserveState/Scroll contract; page consumes the helper and renders the alert from `loadFailed` | unit (`node:test`) + frontend gates | `node --test resources/js/pages/observability/reload-options.test.mjs` + `npm run types:check && eslint && npm run build` | ✅ | ✅ green |
| 01-07-T1 | 07 | 4 | OBS-02 | T-01-12 | Watchdog resolves owner BEFORE claiming the day key; no-owner detection leaves the key unclaimed (negative control fails on pre-fix order) | feature | `./vendor/bin/pest tests/Feature/Console/PublishWatchdogCommandTest.php` | ✅ | ✅ green |
| 01-07-T2 | 07 | 4 | OBS-02 | T-01-12 | Owner-present detection claims the D-15 key once and dispatches exactly one alert across repeated same-day runs | feature | `./vendor/bin/pest tests/Feature/Console/PublishWatchdogCommandTest.php` | ✅ | ✅ green |
| 01-08-T1 | 08 | 4 | OBS-01 | T-01-13 / T-01-14 | `failed()` emits exactly one correlated `finalize(failed)` after the ownership transaction commits; stale/wrong-lease/handoff runs emit nothing; repeated `failed()` is idempotent | unit | `./vendor/bin/pest tests/Unit/Jobs/PublishPostJobTest.php` | ✅ | ✅ green |
| 01-08-T2 | 08 | 4 | OBS-01, OBS-03 | T-01-14 | Retryable rethrow has no action-level finalize; retry-then-finalize counts as one failed attempt at a 0% rate | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php` + `tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php` | ✅ | ✅ green |
| 01-08-T3 | 08 | 4 | OBS-02, OBS-03 | T-01-13 | End-to-end: exhaustion → one correlated terminal row → failed bucket → exactly one `watchdog:exhausted` outbox alert | feature (e2e) | `./vendor/bin/pest tests/Feature/PublishExhaustionObservabilityTest.php` | ✅ | ✅ green |

*Status: ⬜ pending · ✅ green · ❌ red · ⚠️ flaky · manual-only = human checkpoint, not an automated gap*

**Audit result (2026-11-29, gap-closure re-audit):** 16 mapped automated test files executed —
**37 PHP tests / 230 assertions, all green** across the five touched PHP suites (watchdog 11,
job 11, exhaustion e2e 1, action instrumentation, aggregates) plus **6/6 `node:test` cases** for
the period-reload helper. Full suite: **1651 tests, 1648 passed + 3 known platform-only errors**
(symlink ×2, `proc_open(/dev/null)` ×1) — the pre-existing Windows-only trio, no new failures.
Pint `--test`: pass. PHPStan level 7: 0 errors. `npm run types:check`: exit 0.

*Prior audit (same date, pre-gap-closure, preserved for the record): 13 mapped test files,
71 tests / 630 assertions green; full suite 1645 tests / 1642 passed + 3 platform-only errors;
one transient `PostsyncerOffTest` timing flake passed on isolated re-run and did not recur.*

### Gap Closure Evidence

Three threat-surface behaviors in the seeded map had a threat ref but no named test path. All
three were already covered by behavioral tests present on disk (added in commit `480b83e`) and
were verified green individually (6 tests / 88 assertions) during this audit — no new test
files were needed:

| # | Requirement | Threat Ref | Test (behavioral assertion) | Command | Status |
|---|-------------|-----------|-----------------------------|---------|--------|
| 1 | OBS-01 | T-01-01 / V7 | `PublishPostActionInstrumentationTest::test_event_payloads_use_whitelisted_keys_only_and_never_carry_the_workspace_api_key` + `PublishToSocialreinsInstrumentationTest::test_event_payloads_use_whitelisted_keys_only_and_never_carry_the_webhook_secret_or_set_token` | `./vendor/bin/pest --filter='...whitelisted_keys_only...'` | ✅ green |
| 2 | OBS-03 | T-01-09 | `ObservabilityPageTest::test_another_workspaces_events_never_reach_the_page_props` + `DashboardTest::test_the_home_publish_health_card_ignores_another_workspaces_events` | `./vendor/bin/pest --filter='...another_workspaces...'` | ✅ green |
| 3 | OBS-04 | T-01-07 / T-01-SC | `PublishErrorContextTest::test_sentry_pii_is_off_by_default_and_tracing_is_unsampled` + `test_the_sentry_sdk_is_pinned_to_a_stable_4_x_release` | `./vendor/bin/pest --filter='...sentry_pii...\|...stable_4_x...'` | ✅ green |

A fourth gap — the plan 01-05 visual/interaction contract (SUMMARY coverage D7,
`human_judgment: true`) — has no reliable automated proxy and is recorded under Manual-Only
below. OBS-04 end-to-end SaaS delivery and real Telegram alert arrival remain the two
pre-existing manual checkpoints.

---

## Wave 0 Requirements

- [x] `composer install` — vendor tree installed; all Pest/phpstan commands runnable
- [x] `tests/Unit/Support/Observability/PublishEventRecorderTest.php` — recorder contract incl. D-07 trio (01-01 T1/T3)
- [x] `tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php` — per-stage events, rollback survival (01-01 T2)
- [x] `tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php`, `tests/Unit/Actions/Socialreins/PublishToSocialreinsInstrumentationTest.php` — video/SocialReins stages (01-02 T1/T2)
- [x] `tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php`, `tests/Unit/Support/Socialreins/SocialreinsClientInstrumentationTest.php` — provider_http events (01-02 T3)
- [x] `tests/Feature/Console/PublishWatchdogCommandTest.php` + `tests/Feature/Console/PrunePublishEventsCommandTest.php` — watchdog conditions, D-15 dedup, prune boundaries (01-03)
- [x] `tests/Unit/Support/Observability/PublishErrorContextTest.php` — Sentry context seam with spy binding (01-04 T2)
- [x] `tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php` + `tests/Feature/ObservabilityPageTest.php` — aggregates + page (01-05 T1/T2)
- [x] `resources/js/pages/observability/reload-options.test.mjs` — all three failure channels + success contract (01-06, gap closure)
- [x] `tests/Feature/Console/PublishWatchdogCommandTest.php` — +2 `alertFor()` recipient-ordering regressions (01-07, gap closure)
- [x] `tests/Unit/Jobs/PublishPostJobTest.php` + `tests/Feature/PublishExhaustionObservabilityTest.php` (+ action/aggregate assertions) — terminal exhaustion event, dedup, failed bucket, watchdog alert (01-08, gap closure)
- [x] All 16 mapped test files present on disk and green; Wave 0 is complete.

---

## Manual-Only Verifications

| Behavior | Requirement | Why Manual | Test Instructions |
|----------|-------------|------------|-------------------|
| Publish-path exceptions delivered end-to-end to Sentry SaaS | OBS-04 | Requires live Sentry project + DSN (human SaaS provisioning; plan 01-04 Task 3 checkpoint, deferred by user 2026-11-23) | Set SENTRY_LARAVEL_DSN in Railway env → `php artisan sentry:test` → trigger one probe exception in staging → confirm issue visible with workspace/stage tags after a real publish. Tracked in `01-USER-SETUP.md` / `deferred-items.md` (status: open). |
| Watchdog alert arrives on the operator's Telegram | OBS-02 | Requires the real Telegram bot connection (per-workspace config); outbox delivery verified by feature tests | While a stuck fixture exists (or in staging), confirm the operator chat receives the watchdog message with content id/state and that a second run the same day does not re-alert |
| Observability page / home-card visual and interaction contract (01-UI-SPEC; SUMMARY 01-05 coverage D7) | OBS-03 | Rendered appearance, exact-copy layout, partial-reload dim, truncation and dark-mode feel have no reliable automated proxy; copy/aria/token usage is asserted in code and compiles clean | Log in → `/dashboard/observability`: heading 'Observability', lead 'How reliably content is reaching its platforms.', tabbar Today/7 days/30 days/90 days with 7 days selected; zero events → four zero tiles, rate '—' (faint ink) and 'No publish activity in this period.'; seed one succeeded + one failed finalize event → counts 1/1, '50%', green/red stacked bar, one outcome row with mono id and Succeeded/Failed pill; click '30 days' → metrics dim to 60% and update without a skeleton; check dark mode and the dashboard home 'Publish health' first card linking to the page. |

---

## Validation Sign-Off

- [x] All tasks have `<automated>` verify or Wave 0 dependencies
- [x] Sampling continuity: no 3 consecutive tasks without automated verify
- [x] Wave 0 covers all MISSING references
- [x] No watch-mode flags
- [x] Feedback latency < 180s
- [x] `nyquist_compliant: true` set in frontmatter

**Approval:** re-approved 2026-11-29 after the gap-closure wave — Nyquist re-audit: 16/16 mapped
test files green (37 PHP tests / 230 assertions + 6 `node:test` cases), Wave 0 complete, full suite
1651 tests / 1648 passed apart from the 3 documented Windows-platform errors; Pint, PHPStan level 7
and `types:check` clean. The three previously flagged behavior gaps now have named automated tests
(01-06 failure channels, 01-07 watchdog recipient ordering, 01-08 retry-exhaustion accounting).
3 behaviors remain manual-only (Sentry end-to-end delivery, real Telegram arrival,
visual/interaction contract).
*Prior approval (same date, pre-gap-closure, preserved): 13/13 mapped files green, Wave 0 complete,
1 transient `PostsyncerOffTest` timing flake re-verified green in isolation and did not recur.*

---

## Validation Audit 2026-11-29

| Metric | Count |
|---|---|
| Gaps found | 4 |
| Resolved | 3 |
| Escalated | 1 |

## Validation Audit 2026-11-29 (gap-closure re-audit)

| Metric | Count |
|---|---|
| Gaps found | 0 |
| Resolved | 0 |
| Escalated | 0 |

Three new gap-closure tasks (01-06/07/08) were added to the Per-Task Map and verified green; no
gaps remained to resolve or escalate.
