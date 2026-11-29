---
phase: 01-publish-observability-monitoring
plan: 07
subsystem: observability
tags: [watchdog, dedup, cache, alerting, gap-closure, regression-tests]

# Dependency graph
requires:
  - phase: 01-03 (watchdog + outbox alerting)
    provides: PublishWatchdogCommand::alertFor(), SendPublishWatchdogAlertAction, D-15 day-key + outbox logical_key dedup, existing nine-case watchdog feature test
provides:
  - "alertFor() resolves workspace/team owner before claiming the D-15 day key — a condition with no recipient no longer burns the key (WR-02 closed)"
  - "Two Regression tests: no-owner detection leaves the day key unclaimed; owner-present detection claims once and dispatches once"
  - "Proof the no-owner case fails on the pre-fix statement order (Cache::add before recipient resolution)"
affects: [01-08 (publish-path finalize gap WR-03), operator alerting reliability, SC 2 'no silent stuck posts']

# Actuals (#2632) — same estimateTokens scale as the plan (chars/4 over the realized diff)
actuals:
  tokens: 1015
  tasks: 2
  commits: 2
plan_head_before: e09d16e7ac7a0924d7266869ab63c192d2bb0d59
plan_head_after: ad84d427cdb79e7312f3482a3baa573fe8b8a4dd
commits: 2

# Tech tracking
tech-stack:
  added: []
  patterns:
    - "Observer-side invariant: resolve the notification recipient BEFORE consuming an atomic dedup key, so a transiently recipient-less condition is not suppressed for the dedup window"
    - "Private-method regression testing via (new \\ReflectionMethod(Class::class, 'method'))->invoke(...) with a Mockery action mock — follows the repo's existing reflection idiom (no setAccessible on PHP 8.x)"

key-files:
  created: []
  modified:
    - app/Console/Commands/PublishWatchdogCommand.php
    - tests/Feature/Console/PublishWatchdogCommandTest.php

key-decisions:
  - "Statement order is the entire fix: workspace/owner resolution + early return now precede key construction, Cache::add, and handle() — key format, TTL, handle() signature, detection queries, and observe-only boundary are byte-unchanged (CLAUDE.md rules 1/4: no new Action, no second source for the dedup key)"
  - "The no-owner fixture detaches the workspace relation in memory (setRelation('workspace', null)) rather than nulling the NOT NULL FK — prove the recipient-resolution path without violating DB constraints"
  - "The happy-path test keeps connectTelegramBot() for production parity and uses a freshly loaded post, so the real workspace->team->owner chain resolves inside alertFor() while the action itself is mocked"

patterns-established:
  - "Regression tests for dedup-ordering defects assert the cache key is untouched on the early-return path and claimed exactly once on the happy path"
  - "Gap-closure verification includes a negative control: temporarily restore the pre-fix source from git and confirm the new test fails there, then restore the fix"

requirements-completed: [OBS-02]

coverage:
  - id: D1
    description: "alertFor() resolves the alert recipient before claiming the daily dedup key; no-owner detection leaves the day key unclaimed and dispatches nothing"
    requirement: OBS-02
    verification:
      - kind: unit
        ref: "tests/Feature/Console/PublishWatchdogCommandTest.php#test_alert_for_does_not_claim_the_day_key_when_no_owner_can_be_resolved"
        status: pass
      - kind: other
        ref: "negative control: same test run against pre-fix source (commit e09d16e) — failed 'Failed asserting that true is false.'"
        status: pass
    human_judgment: false
  - id: D2
    description: "Owner-present detection still claims the D-15 day key once and dispatches exactly one alert across repeated same-day runs"
    requirement: OBS-02
    verification:
      - kind: unit
        ref: "tests/Feature/Console/PublishWatchdogCommandTest.php#test_alert_for_claims_once_and_dispatches_when_owner_is_present"
        status: pass
    human_judgment: false
  - id: D3
    description: "All nine pre-existing watchdog detection/dedup/outbox/fallback behaviors remain green; style check clean on both files"
    requirement: OBS-02
    verification:
      - kind: integration
        ref: "php -d memory_limit=4G ./vendor/bin/pest tests/Feature/Console/PublishWatchdogCommandTest.php (11 passed, 40 assertions)"
        status: pass
      - kind: other
        ref: "./vendor/bin/pint --test app/Console/Commands/PublishWatchdogCommand.php tests/Feature/Console/PublishWatchdogCommandTest.php"
        status: pass
    human_judgment: false

duration: 6min
completed: 2026-11-29
status: complete
---

# Phase 01 Plan 07: Watchdog dedup recipient-ordering gap closure Summary

**Watchdog alertFor() now resolves the operator recipient before claiming the D-15 day key, so a stuck publish detected before an owner exists still alerts on the first same-day run after one appears (WR-02 closed).**

## Performance

- **Duration:** 6 min
- **Started:** 2026-11-29T10:00:57Z
- **Completed:** 2026-11-29T10:06:06Z
- **Tasks:** 2
- **Files modified:** 2

## Accomplishments

- Reordered `PublishWatchdogCommand::alertFor()`: workspace/team-owner resolution and the no-recipient early return now precede `$key`/`$ttl` construction and `Cache::add()`, with an inline comment recording the invariant.
- Added two regression tests: a detached-relation post proves no day key is claimed and no dispatch occurs without an owner; a connected-owner post proves two same-day invocations claim the key once and call `handle()` once.
- Negative control confirmed the new no-owner test fails against the pre-fix source (`Failed asserting that true is false.`) and passes with the fix — guarding against reintroduction.
- All 9 pre-existing watchdog tests plus the 2 new ones pass (11 tests, 40 assertions); pint clean on both modified files; observe-only command boundary and outbox dedup format unchanged.

## Task Commits

Each task was committed atomically:

1. **Task 1: Resolve the alert recipient before claiming the daily dedup key** - `df6cde6` (fix)
2. **Task 2: Regression tests — missing owner keeps the key, later owner still alerts** - `ad84d42` (test)

**Plan metadata:** `ad84d42` (docs: complete plan — committed last)

## Files Created/Modified

- `app/Console/Commands/PublishWatchdogCommand.php` - `alertFor()` reordered: recipient resolution + early return now before the `Cache::add()` day-key claim; invariant comment added; key format/TTL/handle call byte-unchanged.
- `tests/Feature/Console/PublishWatchdogCommandTest.php` - Two new `alertFor()` regression tests plus Mockery/command imports; the nine existing tests were left unchanged.

## Decisions Made

- The fix is strictly a statement-order change inside one private method — no new Action, Service, config key, or dependency (CLAUDE.md rules 1/4; no second home for the dedup key format).
- Simulate a missing recipient by detaching the `workspace` relation in memory instead of nulling a NOT NULL FK; the happy path uses `connectTelegramBot()` plus a freshly loaded post so the real owner chain resolves while `SendPublishWatchdogAlertAction` is mocked.

## Deviations from Plan

None - plan executed exactly as written. (Pint removed empty constructor parentheses on `new PublishWatchdogCommand` to match the project's `new_with_parentheses` style; no behavior change and no other lines were touched.)

## Issues Encountered

- Local `.env` points the test DB at 127.0.0.1:5432 with failing password auth. Ran the targeted Pest commands with inline `DB_*` overrides to the disposable `gsd-testing-pg` container on port 5544, per the task notes; no files were changed for this.
- `phpstan analyse` on the touched test file reports 11 `method.nonObject` errors on `artisan()->...` chains. Verified the identical 11 errors on the pre-change commit (`e09d16e`), so zero were introduced by this plan — pre-existing static-analysis noise, out of scope per the scope-boundary rule, not suppressed or fixed.
- The regression negative control temporarily wrote the pre-fix source to disk and restored the fixed file in a `finally` block; `git status` confirms both production files match their committed state.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- WR-02 is closed: a condition detected while no owner resolves no longer consumes the day key, and the next same-day run after an owner appears dispatches exactly one alert through the existing outbox path.
- Remaining phase-01 review gaps are owned elsewhere: WR-01 (observability page failure channels, plan 01-06) and WR-03 (retry-exhausted finalize events, plan 01-08).
- No publish-state mutation, requeue, or new write path was added; the command remains observe-only.

## Self-Check: PASSED

- Verified present: `app/Console/Commands/PublishWatchdogCommand.php`, `tests/Feature/Console/PublishWatchdogCommandTest.php`, `01-07-SUMMARY.md`
- Verified commits reachable from HEAD: `df6cde6` (Task 1), `ad84d42` (Task 2)

---
*Phase: 01-publish-observability-monitoring*
*Completed: 2026-11-29*
