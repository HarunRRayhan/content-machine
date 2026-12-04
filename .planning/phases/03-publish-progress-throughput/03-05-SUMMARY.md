---
phase: 03-publish-progress-throughput
plan: 05
subsystem: testing
tags: [postsyncer, pest, postgresql, concurrency, fan-out, all-or-nothing, observability]
requires:
  - phase: 03-04
    provides: "Post fan-out parent/child jobs, token-checked group checkpoints and the aggregate() predicate"
  - phase: 03-07
    provides: "Video fan-out parity with parent-only finalization"
provides:
  - "Real-PostgreSQL proof that two sibling settlements create exactly one public group"
  - "All-or-nothing aggregation in both publish actions, with one correlated outcome event on a blocked sibling"
  - "Order-independent finalization plus zero/one-group boundary proofs"
affects: [PUB-04, OBS-03 publish-success contract, publish-path PR review gate]
actuals:
  tokens: 13438
  tasks: 3
  commits: 2
tech-stack:
  added: []
  patterns:
    - "Locked snapshot of all sibling publish_groups rows before the sole final-state write"
    - "Outcome event recorded after the enclosing DB::transaction returns (D-07)"
    - "Bus::fake capture of ShouldBeUnique child jobs in tests"
key-files:
  created:
    - tests/Concerns/PublishGroupConcurrencyFixture.php
    - tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php
  modified:
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Actions/Postsyncer/PublishVideoAction.php
    - tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php
key-decisions:
  - "D-18 re-confirmed by the user as preserve-all-or-nothing: no partial state, no publish_state flip on a failed sibling, and no OBS-03 redefinition"
  - "The parent derives published groups from the locked publish_groups rows instead of the JSON mirror, so settlement order cannot change the final outcome"
  - "Stale run-token deliveries and zero-group boundaries stay silent no-ops; only a genuine sibling failure emits one outcome event"
requirements-completed: [PUB-04]
coverage:
  - id: D1
    description: "Two sibling settlements against the real PostgreSQL table create exactly one public group; the loser fails its run-token fence"
    requirement: PUB-04
    verification:
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_tracer_two_sibling_groups_create_exactly_one_public_group"
        status: pass
    human_judgment: false
  - id: D2
    description: "The composite unique index rejects duplicate rows and lockForUpdate takes a real PostgreSQL relation lock"
    requirement: PUB-04
    verification:
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_duplicate_composite_key_is_rejected_by_the_unique_index"
        status: pass
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_sibling_row_is_locked_for_update_under_postgresql"
        status: pass
    human_judgment: false
  - id: D3
    description: "Failed sibling keeps publish_state untouched, leaves successful rows queryable and emits one correlated outcome event on post and video"
    requirement: PUB-04
    verification:
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_failed_sibling_prevents_success_flip"
        status: pass
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_video_failed_sibling_prevents_success_flip"
        status: pass
    human_judgment: false
  - id: D4
    description: "Zero planned groups dispatch no child and cause no state flip; one planned group dispatches one child and finalizes on settlement"
    requirement: PUB-04
    verification:
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_zero_planned_groups_creates_no_child_and_no_state_flip"
        status: pass
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_one_planned_group_creates_one_child_and_parent_finalizes"
        status: pass
    human_judgment: false
  - id: D5
    description: "Reversing the child settlement order yields the same final publish_state and published groups"
    requirement: PUB-04
    verification:
      - kind: integration
        ref: "tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php#test_final_state_is_order_independent"
        status: pass
    human_judgment: false
  - id: D6
    description: "Phase 2 golden and invariant suites remain byte-unchanged and pass"
    requirement: PUB-04
    verification:
      - kind: unit
        ref: "php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php"
        status: pass
    human_judgment: false
duration: 22min
completed: 2026-12-05
status: complete
plan_head_before: 197b65674f0e5dfd46da4200660f22edf4ab9e9f
plan_head_after: e9040197af4f315e96f9cde0997ec648116e8957
---

# Phase 03: Publish Progress & Throughput Plan 05 Summary

**Real-PostgreSQL sibling-race guard plus all-or-nothing fan-out aggregation in both publish actions, with one correlated outcome event and order-independent finalization**

## Performance

- **Duration:** 22 min
- **Started:** 2026-12-05T03:13:02+06:00
- **Completed:** 2026-12-05T03:35:29+06:00
- **Tasks:** 3 (1 tracer, 1 decision checkpoint, 1 auto)
- **Files modified:** 4 (2 created, 2 actions changed)

## Accomplishments

- Proved the duplicate-delivery guard against the real `publish_groups` table: two sibling settlements produce exactly one public group, the stale replay is fenced by run/lease tokens, the composite unique index rejects duplicates and `lockForUpdate()` holds a real PostgreSQL relation lock.
- Enforced D-18 in `PublishPostAction::aggregate()` and `PublishVideoAction::aggregate()`: a failed, uncertain, capped or missing sibling never flips `publish_state`, no `partial` value is introduced, and successful rows stay private and queryable.
- Recorded exactly one correlated `outcome` event after the aggregation transaction returns on the blocked path, with job id, operation id, run token and a machine-readable reason; no `finalize` event and no OBS-03 change.
- Made finalization order-independent by deriving the published groups from the locked sibling rows rather than the caller's JSON progress mirror.
- Covered zero/one-group boundaries, reverse-order settlement and the video failure twin with named tests; Phase 2 golden and invariant suites stay byte-unchanged.

## Task Commits

Each task was committed atomically:

1. **Task 1 (tracer): Two sibling group jobs against the real PostgreSQL table** — `385bd8e` (feat)
2. **Task 2 (checkpoint:decision): Confirm D-18** — resolved by the user's `preserve-all-or-nothing` answer (no commit)
3. **Task 3 (auto): All-or-nothing aggregation, boundaries and order independence** — `e904019` (feat)

**Plan metadata:** included in the final `docs(03-05)` commit after this SUMMARY.

## Files Created/Modified

- `tests/Concerns/PublishGroupConcurrencyFixture.php` — workspace + PostSyncer settings + sibling group row builder against the real unique index (Task 1).
- `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` — real-DB race proofs plus the five named Task 3 boundary/failure tests.
- `app/Actions/Postsyncer/PublishPostAction.php` — `aggregate()` now locks all sibling rows, blocks the final flip on any non-success row and emits one outcome event; published groups come from locked rows.
- `app/Actions/Postsyncer/PublishVideoAction.php` — video parity for the same all-or-nothing guard, locked derivation and outcome event.

## Decisions Made

- D-18 was re-confirmed by the user as `preserve-all-or-nothing`; no `partial` state was added and OBS-03 success-rate semantics are unchanged.
- The parent remains the only final-state writer (D-17): no last-child counter, trigger, observer or child-side finalization was introduced.
- Stale/fenced run tokens and the zero-group case are silent no-ops; an outcome event is reserved for a real blocked sibling so the operator reconcile path stays meaningful.
- Test child-job capture uses `Bus::fake()` because the child job implements `ShouldBeUnique`; the production fixture still exercises real rows and token checks.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] Finalization derived groups from stale JSON progress instead of the locked rows**
- **Found during:** Task 3 (all-or-nothing aggregation)
- **Issue:** After validating every row, `aggregate()` still built `$publishedGroups` from `$this->completedGroups($progress)` (the caller's JSON mirror). With multiple children, that mirror can lag or be empty, so the final public groups did not necessarily match the rows that satisfied the all-or-nothing guard and depended on settlement order.
- **Fix:** Both aggregators now set `completed_groups` from the locked rows' `request` payloads and map those to the published groups before the sole `finalizeSuccess()` write.
- **Files modified:** `app/Actions/Postsyncer/PublishPostAction.php`, `app/Actions/Postsyncer/PublishVideoAction.php`
- **Verification:** `test_final_state_is_order_independent` plus the one-group test and the unchanged fanout/golden suites all pass.
- **Committed in:** `e904019`

---

**Total deviations:** 1 auto-fixed (1 Rule 1 bug). **Impact:** Required for the plan's order-independence and all-or-nothing guarantees; no scope creep.

## Issues Encountered

- New test helpers initially used `Queue::fake()`, which did not capture the `ShouldBeUnique` child jobs in those fixtures; switched to `Bus::fake()` / `Bus::dispatched()` for reliable child capture. The production rows and token checks are still real.
- Missing `Post`, `Workspace`, `Queue` and `PublishPostGroupJob` imports in the test class caused namespace-resolution errors on the first run; all were added.
- The existing provider HTTP fake returns caption "Sibling race caption", so the one-group fixture was aligned to that caption.
- A verification command accidentally ran two Pest processes concurrently against the shared PostgreSQL test DB and raced migrations; the schema was reset and every suite was rerun serially with green results.
- No authentication gates occurred.

## User Setup Required

None - no external service configuration required. The dedicated PostgreSQL test container `gsd-testing-pg` was already running.

## Known Stubs

None - no TODO/FIXME/placeholder patterns or unwired data sources in changed files.

## Threat Flags

None - all security-relevant changes implement the plan's existing T-3-04 (duplicate guard under real PostgreSQL) and T-3-10 (parent-only final write) mitigations; no new endpoints, auth paths, file access or schema changes were introduced.

## Next Phase Readiness

PUB-04 is complete: one public group under sibling races, zero/one-group boundaries, order-independent finalization and all-or-nothing failure are proven on both publish paths. Golden and invariant suites are byte-unchanged and green; the full suite is 1742/1745 with only the three known pre-existing Windows-only errors (two `symlink(): Permission denied`, one `proc_open(/dev/null)`). Process reminder: this is a publish-path change, so the PR must wait for Harun's explicit in-chat go before merge; no push, merge or history rewrite was performed.

## Self-Check: PASSED

- All created/modified files verified on disk (4 files).
- Task 1 commit `385bd8e` and Task 3 commit `e904019` verified as ancestors of HEAD; measured commit count 2 from the plan ledger `197b656`.
- Golden and invariant files verified byte-unchanged via `git diff --exit-code` and green via Pest (19 passed, 312 assertions).
- No stub patterns and no new threat surface; pint `--test` and PHPStan L7 both exit 0.
