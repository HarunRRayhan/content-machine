---
phase: 02-publish-path-decomposition
plan: 01
subsystem: testing
tags: [pest, postgresql, postsyncer, characterization-tests, invariants]

requires: []
provides:
  - "PublishPathGoldenTest: permanent 13-scenario characterization baseline of post and video publish behavior (publish_state, publish_error, publish_progress JSON shape, provider HTTP sequence, event stage order)"
  - "PublishInvariantsTest: six named ARCH-04 invariant tests (duplicate-after-success with groups/absent groups/empty groups, fail-closed plan hash) on both publish paths"
  - "Green PR-0 gate: no production source changed; all publish-path suites green before extraction"
affects: [02-publish-path-decomposition]

actuals:
  tokens: 13013
  tasks: 3
  commits: 3
  plan_head_before: ea82b7d6ec3f6002c034f58c7b465c563c8ecc04
  plan_head_after: 056b6ed64440a9a7f8b19322ee5c01318fd299f2

tech-stack:
  added: []
  patterns:
    - "Class-based Pest with RefreshDatabase + FakesPublishChannel against the dedicated PostgreSQL test DB, run serially"
    - "Observable-only golden assertions: DB columns, Http::recorded URL sequence, publishEventStages()/stage counts — no private-method assertions"
    - "Named invariant tests re-run unchanged by Plans 02-03 after each extraction"

key-files:
  created:
    - tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php
    - tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
  modified: []

key-decisions:
  - "PR 0 is tests-only: no production source was extracted or altered (D-17/D-20, Pitfall 7)"
  - "Exactly two ARCH-04 invariant concerns are named — duplicate delivery and fail-closed plan hash — with no lease-expiry/run-token/idempotency suites (D-18)"
  - "Golden assertions pin the persisted JSON key order after finalize, and use public freezePlan() rather than reflection on private groupKey() so the suite survives extraction"
  - "The verbatim 'Retry requires a new publish plan.' fail-closed message is triggered by mutating content at the run-start progress write (before assertPlanUnchanged), because mutating during create reaches a different fail-closed site in the monolith"
  - "Video's missing-account failure with null current is pinned as NOT matching LegacyPublishProgress::isMissingAccountFailure; the ordinary retryable path drives the successful re-run"
  - "D-16 process gate remains: this publish-path PR must not be merged until Harun gives explicit in-chat approval"

patterns-established:
  - "Golden helper shape: direct-constructed orchestrators, per-path workspace config helpers, provider fakes, progress-shape and stage-order assertions"
  - "Invariant names kept verbatim for Plans 02-03 to re-run unchanged"

requirements-completed: [ARCH-01, ARCH-04]

coverage:
  - id: D1
    description: "Permanent golden characterization suite pinning observable post and video publish behavior before extraction"
    requirement: ARCH-01
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php — 13 passed, 275 assertions"
        status: pass
    human_judgment: false
  - id: D2
    description: "Named duplicate-delivery and fail-closed plan-hash invariant tests on both publish paths, including no-groups and ordering cases"
    requirement: ARCH-04
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php — 6 passed, 37 assertions"
        status: pass
    human_judgment: false
  - id: D3
    description: "D-16 per-PR merge gate — Harun's explicit in-chat go before this publish-path PR is merged"
    verification: []
    human_judgment: true
    rationale: "Chat approval is an external human decision; automation cannot establish it."

duration: 14min
completed: 2026-11-30
status: complete
---

# Phase 2 Plan 01: Publish Path Golden Baseline Summary

**Permanent Pest characterization baseline and named ARCH-04 invariants pinning post/video publish behavior before any monolith extraction**

## Performance

- **Duration:** 14 min
- **Started:** 2026-11-30T15:04:00+06:00
- **Completed:** 2026-11-30T15:18:00+06:00
- **Tasks:** 3 of 3
- **Files created:** 2 (no production source changed)

## Accomplishments

- `PublishPathGoldenTest.php` (821 lines, 13 tests): publish-now success, poll-then-checkpoint, null progress, empty-array progress, plan-drift recovery, uncertain-create reconciliation, and legacy missing-account repair on both paths; every scenario pins `publish_state`, `publish_error`, the full progress shape, exact provider URL sequence, and publish-event stage order.
- `PublishInvariantsTest.php` (317 lines, 6 tests): the two ARCH-04 named concerns with post/video twins — duplicate delivery after success (including absent and empty groups) and fail-closed plan hash. Both duplicate cases assert `Http::assertNothingSent()`; both drift cases assert the verbatim path-specific message and no progress advance before the hash check.
- PR-0 gate is green: existing `PublishPostActionTest` (56), `PublishVideoActionTest` + both instrumentation suites (48), the two new suites (19 combined), and `pint --test --dirty` all pass. No production file was modified.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end golden publish slice** — `1329ee3` (test)
2. **Task 2: Named ARCH-04 invariants** — `d619708` (test)
3. **Task 3: Expand golden baseline and lock PR-0 green gate** — `056b6ed` (test)

**Plan metadata:** `docs(02-01): complete publish path golden baseline plan` — recorded in git log after this file is committed.

## Files Created/Modified

- `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` — permanent characterization suite (created)
- `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` — named ARCH-04 invariant suite (created)

## Decisions Made

- Kept PR 0 tests-only; the baseline must reflect the untouched monolith (D-17/D-20).
- Assertions target observable state only; the golden suite never calls a private Action method. The legacy fixture uses the public `freezePlan()` for its group key so it keeps working after `PublishState`/`PlanReconciler` extraction.
- Named invariant test names match the plan verbatim; video twins carry an explicit suffix.
- The fail-closed hash invariant mutates content at the run-start progress write, not during create, to reach the `assertPlanUnchanged` message required by the plan.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] PostgreSQL test container was stopped at execution start**
- **Found during:** Task 1 (first `<verify>` run)
- **Issue:** The plan's precondition declared `gsd-testing-pg` running, but Pest failed with `connection refused` on 127.0.0.1:5544; `docker ps -a` showed `Exited (255)`.
- **Fix:** Restarted the existing container with `docker start gsd-testing-pg` and confirmed it listening on 0.0.0.0:5544; no source or config change was made.
- **Files modified:** none (environment only)
- **Verification:** The same Pest command then passed (2 tests, 39 assertions), and every later suite run succeeded.
- **Committed in:** `1329ee3` (task commit; no environment change committed)

**2. [Rule 1 - Bug] Plan-drift fixture reached the wrong fail-closed site**
- **Found during:** Task 2 (first `<verify>` run)
- **Issue:** Copying the existing "mutate during create" fixture produced `The ... changed while the PostSyncer publish was running. The external groups were not finalized in Content Machine.` — not the verbatim `Retry requires a new publish plan.` message the plan requires.
- **Fix:** Mutate the content via a `Post::saved`/`Video::saved` listener at the run-start progress write (after plan creation, before `assertPlanUnchanged`). The verbatim message now fires before any provider request, and `Http::assertNothingSent()` proves the ordering.
- **Files modified:** `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php`
- **Verification:** `PublishInvariantsTest` passed 6/6 with 37 assertions; drift cases assert the exact message and zero provider requests.
- **Committed in:** `d619708` (task commit)

---

**Total deviations:** 2 auto-fixed (1 Rule 3 blocking environment issue, 1 Rule 1 correctness issue)
**Impact on plan:** No scope creep. Both fixes preserve the plan's intent; no production source changed.

## Issues Encountered

- The persisted `publish_progress` key order after finalize differs from the run-start insertion order. The golden helper pins the observed finalize order (`state, current, options, version, plan_hash, run_token, operation_id, planned_groups, completed_groups`) because JSON key order is part of the observable payload.
- The video legacy missing-account case has `current === null` after the first failure, so `LegacyPublishProgress::isMissingAccountFailure()` returns false; the suite pins that observable behavior and still verifies the successful retry after the config fix.
- PHP startup warns about a missing `pdo_firebird` extension and SNMP MIBs on every PHP invocation. Pre-existing environment noise, unrelated to this plan; no action taken.

## User Setup Required

None — no external service configuration required. (The existing PostgreSQL test DB was restarted during execution; no new credentials or env vars were introduced.)

## Next Phase Readiness

- Plans 02-05 can extract clients, `PublishState`, media resolution, and plan reconciliation with a permanent behavior baseline to re-run unchanged after every PR.
- Blocker/process gate: per D-16 and CLAUDE.md, this publish-path PR must wait for Harun's explicit in-chat go before merge. Do not start Plan 02's contracts work until PR 0 is green **and** approved; one approval does not cover later PRs.

## Self-Check: PASSED

- Both created test files exist on disk; SUMMARY.md exists at the phase path.
- All three task commits (`1329ee3`, `d619708`, `056b6ed`) are ancestors of HEAD.
- No stub/TODO patterns in either created test file.
- STATE.md / ROADMAP.md / REQUIREMENTS.md were not modified by this plan.

---
*Phase: 02-publish-path-decomposition*
*Completed: 2026-11-30*
