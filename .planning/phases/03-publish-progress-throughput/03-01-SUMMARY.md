---
phase: 03-publish-progress-throughput
plan: 01
subsystem: database
tags: [postgres, checkpoint, publish-groups, duplicate-guard, laravel, pest, tdd]

requires:
  - phase: 02-publish-path-decomposition
    provides: PublishState as the single publish-state boundary, PlanReconciler canonical hash helpers, and the permanent golden/invariant suites
provides:
  - Additive publish_groups table with a composite (workspace, subject, slot, sequence) unique index
  - Thin workspace-scoped PublishGroup model
  - PublishState-owned group row + publish_progress JSON dual-write inside one locked transaction
  - Fail-closed validation with correlated invalid_progress events and idempotent replay
  - SocialReins and video checkpoint rows in the same polymorphic table
affects:
  - 03-02-publish-group-buckets
  - 03-03-publish-wait-rerelease
  - 03-04-publish-fanout
  - 03-05-publish-group-fanout-concurrency

actuals:
  tokens: 9844
  tasks: 3
  commits: 4

tech-stack:
  added: []
  patterns:
    - Additive-only migration with a non-destructive down() and DB-level duplicate guard
    - Single-writer checkpoint ownership inside PublishState, no repository layer
    - Deterministic TDD RED/GREEN commits with JUnit RED evidence

key-files:
  created:
    - database/migrations/2026_11_30_000001_create_publish_groups_table.php
    - app/Models/PublishGroup.php
    - tests/Unit/Support/Postsyncer/PublishStateTableTest.php
  modified:
    - app/Support/Postsyncer/PublishState.php
    - app/Actions/Socialreins/PublishToSocialreinsAction.php

key-decisions:
  - Row identity is (workspace_id, subject_type, subject_id, slot, sequence) with payload_hash in a separate column so re-plans refreshing signed media URLs cannot change the row key (D-07).
  - PublishState remains the sole writer of both the row and the JSON mirror; SocialReins calls a static saveGroupCheckpoint so no Action constructor changes (D-06, Pitfall 5).
  - Missing/corrupt rows fail closed before any mirror write; one correlated event is recorded after the transaction (D-05, D-07).
  - Resume validation checks the latest sequence per slot; identical-key replays stay no-ops even when payload hash drifts (D-07).
  - The JSON mirror stays write-only for legacy readers during Phase 3; no reader migrated and no in-flight job backfilled (D-02, D-04).

requirements-completed: [PUB-01]

coverage:
  - id: D1
    description: Additive publish_groups table with workspace FK, composite unique index and non-destructive down()
    requirement: PUB-01
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PublishStateTableTest.php#tracer_group_checkpoint_writes_table_and_json_mirror
        status: pass
    human_judgment: false
  - id: D2
    description: One locked transaction writes the publish_groups row and the publish_progress JSON mirror with publish_state unchanged
    requirement: PUB-01
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PublishStateTableTest.php#tracer_group_checkpoint_writes_table_and_json_mirror
        status: pass
    human_judgment: false
  - id: D3
    description: Missing/corrupt rows fail closed with the verbatim message and a correlated event after the transaction; a post or video state is untouched
    requirement: PUB-01
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PublishStateTableTest.php#fail_closed|duplicate_checkpoint|group_rows_order
        status: pass
    human_judgment: false
  - id: D4
    description: Duplicate replay is a no-op, retries append sequenced rows, and resume validates the latest sequence
    requirement: PUB-01
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PublishStateTableTest.php#resumed_retry_validates_latest_sequence_for_each_group
        status: pass
    human_judgment: false
  - id: D5
    description: SocialReins group creation and video checkpoints write rows with the correct provider/subject_type while socialreins_groups stays the settled authority
    requirement: PUB-01
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PublishStateTableTest.php#socialreins_group_creates_checkpoint_row
        status: pass
    human_judgment: false
  - id: D6
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. PR URL must be pasted in chat and approved before squash-merge.

plan_head_before: ddc146e16863b13e19611547a9ed10886ee1905b
plan_head_after: 7f056b7e39bd5e7eec00cd957a6df5d6e7590440
duration: 15min
completed: 2026-11-30
status: complete
---

# Phase 03 Plan 01: Publish Group Checkpoint Table Summary

**Polymorphic publish_groups table with PublishState-owned dual-write, fail-closed validation, idempotent replay, and SocialReins/video checkpoint rows**

## Performance

- **Duration:** 15 min
- **Started:** 2026-11-30T13:52:24Z
- **Completed:** 2026-11-30T14:07:18Z
- **Tasks:** 3 of 3
- **Files modified:** 5 source/test files (plus 2 planning docs)

## Accomplishments

- Added an additive `publish_groups` migration: workspace FK, `subject_type`/`subject_id`, `provider`, `slot`, `sequence`, separate `payload_hash`, lease/run tokens, plain group index, and the `publish_groups_slot_sequence_unique` composite unique index; `down()` leaves the table in place.
- Added a thin `App\Models\PublishGroup` with the `BelongsToWorkspace` concern, array casts and no business logic or repository layer.
- Extended `PublishState::saveProgressForRun()` so one locked transaction validates the targeted group row, upserts it with `insertOrIgnore`, and only then writes the JSON mirror; `alreadySucceeded()` and recorder-after-transaction ordering are unchanged.
- Added `PublishState::saveGroupCheckpoint()`, `assertGroupRowsForRun()` and `groupPayloadHash()` (built on `PlanReconciler::canonicalJson()` + `stableMediaUrl()`). Missing, partial or corrupt rows throw the verbatim `PostsyncerException` and emit one `invalid_progress` event carrying job/content/operation/run ids after commit.
- Wired SocialReins group creation to checkpoint a `provider = 'socialreins'` row keyed by language slot + group sequence while `socialreins_groups` stays the settled-state authority; the video path writes the same row shape with no model lease columns.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end normalized group checkpoint** - `38d25d1` (feat — migration, model, dual-write, tracer test)
2. **Task 2: Fail-closed rows, replay, ordering** - `d74904a` (test/RED), `6bf68ff` (feat/GREEN)
3. **Task 3: Both providers and video path** - `7f056b7` (feat)

**Plan metadata:** `72077f1` (docs: complete plan)

## Verification

- `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTableTest.php` — 8 passed, 53 assertions.
- Plan filter `--filter='fail_closed|duplicate_checkpoint|group_rows_order'` — 4 passed, 24 assertions.
- `PublishPathGoldenTest.php` + `PublishInvariantsTest.php` — 19 passed, 312 assertions; both files byte-unchanged (`git diff --exit-code` clean).
- `./vendor/bin/pint --test --dirty` — passed.
- `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — passed, 0 errors.
- Tracer feedback gate: verify re-run after the Task 1 commit, passed end-to-end.
- RED evidence for the Task 2 target test: `RED_EVIDENCE_OK` (JUnit, exit 2, target failed on its own assertion).

## Files Created/Modified

- `database/migrations/2026_11_30_000001_create_publish_groups_table.php` — additive polymorphic checkpoint schema and duplicate guard.
- `app/Models/PublishGroup.php` — thin workspace-scoped model.
- `app/Support/Postsyncer/PublishState.php` — sole writer, fail-closed validation, payload hashing, sequencing.
- `app/Actions/Socialreins/PublishToSocialreinsAction.php` — SocialReins checkpoint call at group creation.
- `tests/Unit/Support/Postsyncer/PublishStateTableTest.php` — real-PostgreSQL tracer, fail-closed, replay, ordering, both providers, video.

## Decisions Made

- Kept the checkpoint writer inside `PublishState` (D-06); `saveGroupCheckpoint()` is static so direct `new PublishToSocialreinsAction(...)` call sites keep working (Pitfall 5).
- Used `insertOrIgnore` on the composite unique index as the idempotent replay guard; retries append a new sequence instead of updating earlier rows (D-07).
- Limited hash enforcement to resumed runs; an identical-key replay tolerates payload drift so re-plans refreshing signed URLs cannot fail a publish.
- Left `socialreins_groups` authoritative for settled results and did not migrate any `publish_progress` reader (D-02).

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] Identical-key replay failed closed on payload hash drift**
- **Found during:** Task 2 (RED run of `test_duplicate_checkpoint_replay_is_idempotent`)
- **Issue:** `saveProgressForRun()` recomputed `payload_hash` from the new progress and compared it to the stored row, so a replay with a changed/refreshed payload threw the corrupt-row exception instead of no-oping.
- **Fix:** Enforce hash equality only when `$requireExistingRow` is true (resume); shape (provider/state/phase) is still validated on every replay.
- **Files modified:** `app/Support/Postsyncer/PublishState.php`
- **Verification:** `test_duplicate_checkpoint_replay_is_idempotent` passes; golden/invariant suites unchanged.
- **Committed in:** `6bf68ff`

**2. [Rule 1 - Bug] Resume validation only checked sequence 1**
- **Found during:** Task 2 (RED run of `test_resumed_retry_validates_latest_sequence_for_each_group`)
- **Issue:** After a retry, the only valid row is at sequence 2; `assertGroupRowsForRun()` looked for sequence 1 and fail-closed a legitimate resumed run.
- **Fix:** Added `latestSequence()` and validate the newest row per slot.
- **Files modified:** `app/Support/Postsyncer/PublishState.php`
- **Verification:** `RED_EVIDENCE_OK` before the fix; target test passes after it.
- **Committed in:** `6bf68ff`

**3. [Rule 1 - Bug] SocialReins job id not captured in the transaction closure**
- **Found during:** Task 3 (`test_socialreins_group_creates_checkpoint_row`)
- **Issue:** The group-creation `DB::transaction` closure did not capture `$jobId`, so the checkpoint row's `run_token` fell back to a synthetic value instead of the job id.
- **Fix:** Added `$jobId` to the closure's `use` list and passed it from `handle()` into `createRows()`.
- **Files modified:** `app/Actions/Socialreins/PublishToSocialreinsAction.php`
- **Verification:** SocialReins test asserts `run_token = 'job-sr-checkpoint'`; full file 8/8 green.
- **Committed in:** `7f056b7`

---

**Total deviations:** 3 auto-fixed (3 Rule 1 bugs). **Impact on plan:** All fixes correct checkpoint identity/replay semantics or event correlation; no scope creep and no deferred plan requirements.

## Issues Encountered

- A misconfigured background verification batch ran the entire Pest suite instead of the filtered command and briefly deadlocked the shared PostgreSQL test DB. The batch was terminated and all task-local and golden verifications were re-run cleanly. The full suite exposed three pre-existing Windows-environment failures (symlink permission and `/dev/null` path); they are unrelated to this plan and logged in `deferred-items.md` rather than fixed.
- PHP startup emits harmless `pdo_firebird` and SNMP MIB warnings on Windows on every PHP invocation; stderr was redirected to files so verification exit codes were read from the real process.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-01 is implemented and test-proven. Later plans can build bounded waits, rate-limit buckets and per-group fan-out on the normalized table.
- Process reminder: every publish-path PR (including this one) must wait for Harun's explicit in-chat go before squash-merge; do not push or merge from this execution.

## Self-Check: PASSED

- Created files verified on disk: migration, `PublishGroup` model, `PublishStateTableTest`.
- All four task commits verified as ancestors of HEAD (`38d25d1`, `d74904a`, `6bf68ff`, `7f056b7`).
- No stub/TODO/FIXME patterns in changed source files; no new threat surface outside the plan's threat model (all group-row queries are workspace-scoped from the subject).

---
*Phase: 03-publish-progress-throughput*
*Completed: 2026-11-30*
