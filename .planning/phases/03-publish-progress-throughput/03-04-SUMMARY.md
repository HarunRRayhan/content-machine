---
phase: 03-publish-progress-throughput
plan: 04
subsystem: publish-throughput
tags: [fan-out, queue, child-jobs, lease-token, run-token, parent-aggregation, postsyncer, pest]

requires:
  - phase: 03-publish-progress-throughput
    provides: publish_groups table with per-group lease/run columns and PublishState checkpoint rows from 03-01
  - phase: 03-publish-progress-throughput
    provides: narrow PublishWaitException and row-backed re-release seam from 03-03
provides:
  - Readonly PublishGroupData child payload DTO with validated fromArray/toArray
  - PublishPostGroupJob with per-slot unique and shared overlap keys and its own lease/run token
  - PublishPostAction fanOut/handleGroup/aggregate with a single shared per-group body
  - Parent-only final transition over all workspace-scoped group rows (allPlannedGroupsCompleted)
  - Opt-in fanOut flag on PublishPostJob and new-enqueue wiring, with legacy synchronous jobs preserved
  - Token-checked PublishState::completeGroupCheckpoint that rejects stale sibling deliveries
affects:
  - 03-05-publish-group-fanout-concurrency
  - 03-07-publish-video-fanout-parity

actuals:
  tokens: 14332
  tasks: 2
  commits: 2

tech-stack:
  added: []
  patterns:
    - Parent orchestrator dispatches one queue child per planned group; the parent alone writes publish_state
    - Typed readonly DTO crosses the queue boundary instead of an untyped array
    - Child row identity is subject + slot + sequence + provider, gated by hash_equals on run and lease tokens
    - One extracted per-group body serves both the legacy serial loop and the fan-out child path

key-files:
  created:
    - app/Data/Postsyncer/PublishGroupData.php
    - app/Jobs/PublishPostGroupJob.php
    - tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php
  modified:
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Actions/Postsyncer/EnqueuePostPublishAction.php
    - app/Support/Postsyncer/PublishState.php
    - app/Jobs/PublishPostJob.php

key-decisions:
  - "The existing PublishPostAction::handle() signature and constructor are byte-compatible; fanOut/handleGroup/aggregate are additive and the serial loop now calls the same extracted per-group body (D-20)."
  - "A child job never calls finalizeSuccess; aggregate() is the sole final-state writer and derives completion from all workspace-scoped rows, making finalization order-independent (D-17)."
  - "Each child carries its own lease token; PublishState::completeGroupCheckpoint hash_equals-checks both run and lease tokens before mutating only that slot's row (D-20, T-3-09)."
  - "Fan-out is opt-in: PublishPostJob::fanOut defaults to false so already serialized jobs keep the legacy path, and only new enqueues pass fanOut: true (D-04)."
  - "No partial state was introduced: aggregate() returns without a final write if any group row is unfinished, failed or uncertain (D-18)."

patterns-established:
  - "Per-group child payload: readonly DTO with explicit fromArray validation and toArray for the queue"
  - "Parent-only aggregation: derive all-children-settled from checkpoint rows with the existing allPlannedGroupsCompleted predicate"

requirements-completed: [PUB-04]

coverage:
  - id: D1
    description: One planned group fans out to exactly one child job carrying a PublishGroupData with slot 0/sequence 1 and one checkpoint row with its own run/lease tokens
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php#test_tracer_one_group_fans_out_and_parent_finalizes_once
        status: pass
    human_judgment: false
  - id: D2
    description: The parent aggregates from all rows and is the only writer of publish_state succeeded, with exactly one finalize event
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php#test_tracer_one_group_fans_out_and_parent_finalizes_once
        status: pass
    human_judgment: false
  - id: D3
    description: A stale run or lease token cannot mutate a sibling group row; only the matching child token settles its slot
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php#test_child_lease_is_scoped_to_its_slot
        status: pass
    human_judgment: false
  - id: D4
    description: New enqueues dispatch PublishPostJob with fanOut true while legacy serialized payloads default to the synchronous path
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php#test_new_enqueue_dispatches_fanout_job
        status: pass
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php#test_legacy_job_payload_keeps_the_synchronous_path
        status: pass
    human_judgment: false
  - id: D5
    description: Direct-constructor compatibility and the Phase 2 golden/invariant suites stay byte-unchanged and green
    requirement: PUB-04
    verification:
      - kind: command
        ref: php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
        status: pass
      - kind: command
        ref: git diff --exit-code -- tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
        status: pass
    human_judgment: false
  - id: D6
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. Do not push or merge this branch from execution.

plan_head_before: 25a87204cce6eb4e5754928f7edea2b842cd0125
plan_head_after: 3593332523765d73310403f9abe13930d8326a26
duration: 9min
completed: 2026-11-30
status: complete
---

# Phase 03 Plan 04: Publish Fan-out Summary

**One child job per planned publish group with its own lease/run token, and a parent-only order-independent final state transition**

## Performance

- **Duration:** 9 min
- **Started:** 2026-11-30T15:10:07Z
- **Completed:** 2026-11-30T15:18:45Z
- **Tasks:** 2 of 2
- **Files modified:** 7 source/test files

## Accomplishments

- Added `PublishGroupData`, a readonly child-payload DTO with validated `fromArray()` and `toArray()`, so no untyped array crosses into the child Action.
- Added `PublishPostGroupJob` with `postsyncer` connection/queue, 900s timeout, 20 tries, and `uniqueId()`/`WithoutOverlapping(...)->shared()` keyed by subject id + slot + run token. It calls `handleGroup()` only and re-releases on a narrow wait.
- Added `PublishPostAction::fanOut()` to claim and prepare the run, freeze the plan, create one `publish_groups` row per slot (sequence 1) with its own lease, and dispatch exactly one child. `handleGroup()` runs the shared per-group body and settles only its own row. `aggregate()` reads all workspace-scoped rows, applies the existing `allPlannedGroupsCompleted()` predicate and calls `finalizeSuccess()` exactly once.
- Extracted the legacy serial `foreach` body into `publishPlannedGroup()`; both the old path and the child path use the same provider calls and checkpoint helpers, so there is one source of provider logic.
- Added `PublishState::completeGroupCheckpoint()` which selects the row by workspace + subject + slot + sequence + provider and `hash_equals`-checks both tokens before any mutation; stale siblings are rejected.
- Added the explicit `fanOut = false` default to `PublishPostJob` and wired new `EnqueuePostPublishAction` dispatches with `fanOut: true`; in-flight serialized jobs keep the synchronous path.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end single-group fan-out** - `4bd3458` (feat — DTO, child job, parent methods, extracted body, tracer test)
2. **Task 2: Per-group lease/run tokens and opt-in enqueue wiring** - `3593332` (feat — enqueue flag and lease-rejection / dispatch tests)

**Plan metadata:** recorded in the final docs commit with STATE.md and ROADMAP.md.

## Verification

- Tracer filter `--filter=tracer_one_group` — 1 passed, 24 assertions.
- Full fan-out + enqueue suite — 12 passed, 70 assertions.
- `PublishPathGoldenTest.php` + `PublishInvariantsTest.php` — 19 passed, 312 assertions; both files byte-unchanged (`git diff --exit-code` clean).
- `PublishPostActionTest` + `PublishPostJobTest` + `PublishWaitRereleaseTest` — 74 passed, 368 assertions.
- `./vendor/bin/pint --test --dirty` — passed; `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — 0 errors.
- Tracer feedback gate: re-ran the full Task 1 `<verify>` after commit and passed end-to-end before expanding to Task 2.
- Source checks: no `finalizeSuccess` in the child job, no last-child counter/trigger/observer, no `partial` state, one `publish_state = succeeded` finalize event.

## Files Created/Modified

- `app/Data/Postsyncer/PublishGroupData.php` — readonly validated child payload.
- `app/Jobs/PublishPostGroupJob.php` — per-group child with slot/run-scoped queue identity.
- `app/Actions/Postsyncer/PublishPostAction.php` — fanOut/handleGroup/aggregate plus shared `publishPlannedGroup()` extraction.
- `app/Support/Postsyncer/PublishState.php` — token-checked child row completion.
- `app/Jobs/PublishPostJob.php` — opt-in `fanOut` flag with unchanged legacy delegation.
- `app/Actions/Postsyncer/EnqueuePostPublishAction.php` — new enqueues opt into fan-out.
- `tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php` — tracer, token-scope, enqueue-flag and compatibility tests.

## Decisions Made

- Kept `handle()` and the constructor source-compatible for direct `new PublishPostAction(...)` sites (Pitfall 5, D-20).
- The child's lease token gates its own row; the parent's lease covers the subject and aggregation only (D-20).
- Aggregation is derived from all rows rather than a finishing-child counter, so completion does not depend on which child finishes last (D-17).
- No automatic parent continuation is re-triggered by a child: children never call `finalizeSuccess`, and the parent calls `aggregate()` as the sole final writer (D-17).

## Deviations from Plan

None - plan executed as written. Two implementation corrections were made during task development and are recorded under Issues Encountered, not as scope changes.

## Known Limitations

- Automatic parent continuation after the last child settles is not wired from the child job in this plan; `aggregate()` is the parent-facing entry point and is invoked by the orchestrator/tracer. The all-or-nothing and real-concurrency proof, including the parent trigger, is the scope of plan 03-05. This is intentional under D-17 (children never finalize) and does not introduce a `partial` state.
- Video fan-out parity remains in 03-07, per the plan's carve-out.

## Issues Encountered

- The initial tracer fixture created a queued post without enqueue-shaped `publish_progress` while passing an `operationId`, so `claimPost()` correctly refused the run. The fixture now seeds the same progress shape `EnqueuePostPublishAction` writes; no production change was needed.
- PHPStan level 7 flagged two type-expression issues in the new code (an unnecessary nullsafe access and a Collection compared to `[]`). Both were fixed at the source with an explicit `PublishGroup` check and `isEmpty()`; no ignore comments or baseline entries were added.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-04's post half is implemented and tested: parent dispatch, per-group child lease/run tokens, parent-only order-independent aggregation and legacy-job compatibility all hold.
- Process reminder: every publish-path PR (including this one) must wait for Harun's explicit in-chat go before squash-merge; do not push or merge from this execution.

## Self-Check: PASSED

- All 7 created/modified source/test files verified on disk.
- Both task commits (`4bd3458`, `3593332`) verified as ancestors of HEAD; measured commit count 2 from the plan ledger.
- No stub/TODO/FIXME/placeholder patterns in changed files; no new threat surface outside T-3-09/T-3-SC.

---
*Phase: 03-publish-progress-throughput*
*Completed: 2026-11-30*
