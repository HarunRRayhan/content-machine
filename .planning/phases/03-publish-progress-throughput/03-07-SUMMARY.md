---
phase: 03-publish-progress-throughput
plan: 07
subsystem: publish-throughput
tags: [fan-out, video, queue, child-jobs, run-token, no-lease, parent-aggregation, postsyncer, pest]

requires:
  - phase: 03-publish-progress-throughput
    provides: PublishGroupData DTO and PublishPostGroupJob shape plus the opt-in fanOut pattern from 03-04
  - phase: 03-publish-progress-throughput
    provides: PublishWaitException release catch on PublishVideoJob from 03-06
provides:
  - PublishVideoGroupJob with per-slot unique/overlap identity keyed by video + slot + run token and no lease columns
  - PublishVideoAction fanOut/handleGroup/aggregate reusing the 03-04 DTO and the existing video allPlannedGroupsCompleted predicate
  - Parent-only final transition: children never call finalizeSuccess and no counter, trigger or observer was added
  - Explicit fanOut=false trailing default on PublishVideoJob so legacy serialized payloads keep the synchronous path
  - Opt-in fanOut:true dispatch in EnqueueVideoPublishAction with the split publish carve-out preserved
  - Video fan-out tests covering one-group tracer, no-lease child, enqueue flag and post parity
affects:
  - 03-05-publish-group-fanout-concurrency
  - phase verification (PUB-04)

actuals:
  tokens: 14711
  tasks: 2
  commits: 2

tech-stack:
  added: []
  patterns:
    - Parent orchestrator dispatches one queue child per planned video group; the parent alone writes publish_state
    - Typed readonly PublishGroupData crosses the video queue boundary instead of an untyped array
    - Video keeps its no-subject-lease asymmetry: startRun() only, never publish_claimed_at / publish_lease_id
    - Opt-in fanOut flag defaults false on the job so already serialized payloads stay synchronous (D-04)

key-files:
  created:
    - app/Jobs/PublishVideoGroupJob.php
  modified:
    - app/Actions/Postsyncer/PublishVideoAction.php
    - app/Actions/Postsyncer/EnqueueVideoPublishAction.php
    - app/Jobs/PublishVideoJob.php
    - tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php

key-decisions:
  - "Video fan-out mirrors 03-04's mechanics but reuses the existing video allPlannedGroupsCompleted() predicate and startRun(); no subject lease column is ever written (D-20)."
  - "EnqueueVideoPublishAction dispatches new publishes with fanOut: true, but split publishes stay on the synchronous finalizeSuccess path via $split === null && ! is_array($progress['split'] ?? null), exactly the 03-04 carve-out (D-16/D-17)."
  - "PublishVideoJob keeps fanOut = false as an explicit trailing default so jobs already serialized on the queue deserialize into the legacy delegation path with no payload rewrite (D-04)."
  - "The child identity is video + slot + run token via uniqueId() and a shared WithoutOverlapping key; the 03-06 PublishWaitException release catch is reused unchanged (T-3-13)."
  - "The tracer drives fanOut, handleGroup and aggregate synchronously; no last-child counter, trigger, observer or partial state was introduced (D-17/D-18)."

patterns-established:
  - "Video/post fan-out parity: same PublishGroupData payload, same parent-only aggregation predicate, child never finalizes"
  - "Opt-in fan-out with a split carve-out: only non-split new enqueues take the per-group path"

requirements-completed: [PUB-04]

coverage:
  - id: D1
    description: One planned video group fans out to exactly one child carrying a PublishGroupData with slot 0/sequence 1 and one checkpoint row with its own run/lease tokens
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_video_one_group_fans_out_and_parent_finalizes_once
        status: pass
    human_judgment: false
  - id: D2
    description: The video parent aggregates all workspace-scoped rows and is the only writer of publish_state succeeded, with exactly one finalize event that preserves existing postsyncer data
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_video_one_group_fans_out_and_parent_finalizes_once
        status: pass
    human_judgment: false
  - id: D3
    description: The video child writes no lease columns, never calls finalizeSuccess and keeps slot/run-token queue identity
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_video_child_does_not_write_lease_columns
        status: pass
    human_judgment: false
  - id: D4
    description: New video enqueues dispatch PublishVideoJob with fanOut true while legacy serialized payloads default to the synchronous path and split publishes stay synchronous
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_new_video_enqueue_dispatches_fanout_job
        status: pass
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_legacy_video_job_keeps_the_synchronous_path
        status: pass
    human_judgment: false
  - id: D5
    description: Video fan-out matches the post shape: same typed child DTO, same public fan-out trio and the same order-independent aggregation predicate
    requirement: PUB-04
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php#test_video_fanout_matches_post_shape
        status: pass
    human_judgment: false
  - id: D6
    description: Phase 2 golden and invariant suites stay byte-unchanged and green; pint and phpstan L7 pass
    requirement: PUB-04
    verification:
      - kind: other
        ref: php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
        status: pass
      - kind: other
        ref: ./vendor/bin/pint --test --dirty && ./vendor/bin/phpstan analyse --memory-limit=1G --no-progress
        status: pass
    human_judgment: false
  - id: D7
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. Do not push or merge this branch from execution.

plan_head_before: 021b5d21005c70518017d62c6f80c5799d8af810
plan_head_after: af97328b695b7a5b2f02fe5b18ec9db8bad552fb
duration: ~3d wall-clock (quota-interrupted across two sessions); <1h active
completed: 2026-12-05
status: complete
---

# Phase 03 Plan 07: Video Fan-out Parity Summary

**Video publishes now fan out one child job per planned group with per-slot run tokens and a parent-only final write, while new enqueues opt in and split/legacy jobs stay synchronous**

## Performance

- **Duration:** ~3d wall-clock (quota-interrupted across two sessions); <1h active execution
- **Started:** 2026-12-02T02:04:22+06:00 (Task 1 commit)
- **Completed:** 2026-12-05T03:11+06:00
- **Tasks:** 2 of 2
- **Files modified:** 5 source/test files

## Accomplishments

- Added `PublishVideoGroupJob`: a 900s/20-try unique child whose `uniqueId()` and shared `WithoutOverlapping` key are `video:<id>:group:<slot>:run:<token>`; it hands a `PublishGroupData` DTO to `handleGroup()` and re-releases on the unchanged 03-06 `PublishWaitException` catch. It never calls `finalizeSuccess()` and writes no lease column.
- Added `PublishVideoAction::fanOut()`, `handleGroup()` and `aggregate()` reusing the 03-04 `PublishGroupData` and the pre-existing video `allPlannedGroupsCompleted()` predicate. `startRun()` replaces `claimPost()`, and finalization merges into the subject's existing `postsyncer` attribute without touching `publish_claimed_at` / `publish_lease_id`. The `handle()` signature and constructor are unchanged.
- Added an explicit trailing `fanOut = false` default to `PublishVideoJob` and a `handle()` branch that calls `fanOut()` only when true; the legacy delegation calls stay byte-for-byte unchanged for in-flight jobs.
- Wired `EnqueueVideoPublishAction::dispatchJob()` to pass `fanOut: true` for new publishes while preserving the 03-04 split carve-out: `fanOut: $split === null && ! is_array($progress['split'] ?? null)`. Split publishes use the synchronous `finalizeSuccess()` path that hands over to SocialReins; serialized legacy payloads stay synchronous with no requeue or backfill.
- Added video fan-out tests: the one-group parent/child/row/final-write tracer, a no-lease source assertion, a legacy-payload compatibility test, the new-enqueue flag assertion and a post-parity test that checks the shared DTO, the shared public trio and the identical order-independent aggregation predicate.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end single-group video fan-out** - `4464b5e` (feat — child job, parent methods, opt-in job flag, tracer/no-lease tests)
2. **Task 2: Opt-in enqueue wiring and post-parity assertions** - `af97328` (feat — enqueue flag with split carve-out, enqueue/parity tests)

**Plan metadata:** recorded in the docs commit with STATE.md and ROADMAP.md.

## Verification

- `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php tests/Unit/Actions/Postsyncer/EnqueueVideoPublishActionTest.php` — **11 passed, 76 assertions** (exit 0).
- `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` — **19 passed, 312 assertions** (exit 0); both files byte-unchanged (`git diff --exit-code` clean).
- `./vendor/bin/pint --test --dirty` — passed (exit 0); `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — **0 errors** (exit 0).
- Source checks: no `finalizeSuccess` in either child job; both child jobs carry `PublishGroupData`; both actions call `allPlannedGroupsCompleted`; no lease columns on `videos`; `PublishVideoAction::handle()` signature and constructor unchanged; no last-child counter, trigger, observer or `partial` state.
- Tracer feedback gate: Task 1's `<verify>` was run and passed before Task 2 expansion (evidence in `4464b5e`).

## Files Created/Modified

- `app/Jobs/PublishVideoGroupJob.php` — per-group child with slot/run-scoped queue identity and the 03-06 wait catch.
- `app/Actions/Postsyncer/PublishVideoAction.php` — fanOut/handleGroup/aggregate over the existing video predicate; no lease writes.
- `app/Jobs/PublishVideoJob.php` — explicit `fanOut = false` trailing default and the opt-in branch.
- `app/Actions/Postsyncer/EnqueueVideoPublishAction.php` — new publishes dispatch with `fanOut: true`, split publishes stay synchronous.
- `tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php` — tracer, no-lease, legacy, enqueue-flag and post-parity tests.

## Decisions Made

- Kept the no-lease video asymmetry: only `startRun()` and run-token fencing; no subject lease column and no new lease write anywhere in the fan-out path (D-20).
- Reused the existing `allPlannedGroupsCompleted()` predicate rather than adding a last-child counter, so aggregation is order-independent and derived from workspace-scoped rows (D-17).
- Preserved the 03-04 split carve-out verbatim on the video enqueue: split publishes need the synchronous `finalizeSuccess()` handover to SocialReins and must not be moved onto the children-only fan-out path.
- Opt-in remains default-off on the job so any payload serialized before this plan keeps the legacy path; no requeue, backfill or payload rewrite was attempted (D-04).

## Deviations from Plan

None - plan executed exactly as written. Task 1 was committed before the quota interruption and was not re-implemented; Task 2 added only the two planned files' changes.

## Issues Encountered

- The PostgreSQL test container `gsd-testing-pg` had exited (status 255), so the first verification run failed with `connection refused` on `127.0.0.1:5544` for all 11 tests. Restarted the existing container (postgres:17, database `testing`, port 5544); every suite then passed. No code change was needed.
- Harmless PHP startup warnings (`pdo_firebird` / SNMP MIB) on Windows were present in stderr; real Pest, Pint and PHPStan exit codes are all 0.

## Known Stubs

None - no stub, TODO, FIXME, placeholder or empty-data pattern exists in the changed files.

## Threat Flags

None - T-3-13 is mitigated as planned: the video child's `uniqueId()` and shared overlap key include video subject id, slot and run token, and no lease column is written. No new network endpoint, auth path, file access pattern or schema change was introduced.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-04 is complete on both PostSyncer paths: parent dispatch, per-group child tokens, parent-only order-independent aggregation and legacy-job compatibility hold for posts and videos, with the video no-lease asymmetry intact.
- All-or-nothing failure behavior and the real concurrency proof remain in 03-05; the Phase 2 golden and invariant suites are green and unchanged.
- Process reminder: this publish-path branch must wait for Harun's explicit in-chat go before any squash-merge; no push or merge was performed from this execution.

## Self-Check: PASSED

- All 5 created/modified files verified on disk and in the committed diff.
- Both task commits (`4464b5e`, `af97328`) verified as ancestors of HEAD; measured count from the persisted plan ledger is 2.
- Golden/invariant suites confirmed byte-unchanged; no stubs, no unexpected deletions, no new threat surface outside T-3-13/T-3-SC.

---
*Phase: 03-publish-progress-throughput*
*Completed: 2026-12-05*
