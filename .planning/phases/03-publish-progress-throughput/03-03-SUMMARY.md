---
phase: 03-publish-progress-throughput
plan: 03
subsystem: publish-throughput
tags: [bounded-wait, job-rerelease, poll-cap, uncertain-checkpoint, postsyncer, queue, pest]

requires:
  - phase: 03-publish-progress-throughput
    provides: publish_groups table with poll_attempt column and PublishState dual-write from plan 03-01
  - phase: 03-publish-progress-throughput
    provides: global in-client publish/sync buckets and retryDelaySecondsFor from plan 03-02
provides:
  - Narrow PublishWaitException carrying a whole-second release delay, slot and reason
  - Short bounded PostSyncer calls (30s API / 60s media download) with no client sleep and no in-client resend on throttle
  - Same-job release with the provider delay, tries=20 and the unchanged [10,60,300] backoff retained only for compatibility
  - Authoritative poll counter and pinned 12-poll cap on the publish_groups row with fail-closed validation
  - Uncertain checkpoint at the cap with no public publish_state flip and one correlated outcome event
  - Row-backed resume authorization through claimPost/prepareProgress for a re-released job
affects:
  - 03-04-publish-fanout
  - 03-06-publish-wait-parity

actuals:
  tokens: 17642
  tasks: 2
  commits: 2
  plan_head_before: 2fff0547d4600072a91c0e2efb4e3761ee734a5b
  plan_head_after: a536ec566f36f6c14f8861dfd6abe8be17095c24

tech-stack:
  added: []
  patterns:
    - Narrow retryable exception crossing a client → Action → job seam; the job owns release()
    - Authoritative state on the checkpoint row because release() re-pushes the original serialized payload
    - Fail-closed row validation before every counter mutation inside one lockForUpdate transaction
    - Recorder-after-transaction with an ids/status/delay-only payload whitelist

key-files:
  created:
    - app/Support/Postsyncer/PublishWaitException.php
    - tests/Unit/Jobs/PublishWaitRereleaseTest.php
  modified:
    - app/Support/Postsyncer/PostsyncerClient.php
    - app/Support/Postsyncer/PublishState.php
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Jobs/PublishPostJob.php
    - tests/Unit/Actions/Postsyncer/PublishPostActionTest.php
    - tests/Unit/Jobs/PublishPostJobTest.php
    - tests/Unit/Support/Postsyncer/PostsyncerClientTest.php
    - tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php
    - tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php

key-decisions:
  - D-08/D-14: PostSyncer stays bounded-poll with no new webhook; the client makes a short call and surfaces a wait, the SAME job re-releases with the delay (no Sleep::for(), no in-client 429 resend).
  - D-10: the authoritative poll counter lives on publish_groups because release() re-pushes the original payload; tries=20 lets the 12-poll application cap govern while [10,60,300] stays byte-unchanged but unused as a schedule.
  - D-11: at poll 13 only the group row becomes uncertain; publish_state is untouched, no finalize event, no automatic reconcile; one outcome event carries job/content/operation/run correlation.
  - Pinned assumption: cap = 12 polls at a 30-second interval (360s cumulative) inside the 900s timeout / 960s visibility envelope; both sides are tested.
  - The zero-wait sync job class keeps its existing PostsyncerException 429 contract; the new wait signal applies only to publish clients.

requirements-completed: [PUB-02]

coverage:
  - id: D1
    description: A throttle 429 or bucket exhaustion surfaces a narrow wait with a typed delay and no worker sleep
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_a_throttled_provider_call_surfaces_a_wait_without_sleeping
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PostsyncerClientTest.php
        status: pass
    human_judgment: false
  - id: D2
    description: The same job re-releases once with the surfaced delay and the row-backed counter advances; no failed path or finalize event
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_tracer_provider_wait_releases_same_job_with_delay
        status: pass
    human_judgment: false
  - id: D3
    description: Poll 12 still releases with delay 30; poll 13 marks only the group uncertain with one correlated outcome event and no publish_state flip
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#poll_cap|uncertain|fail_closed
        status: pass
    human_judgment: false
  - id: D4
    description: Missing or corrupt poll counters fail closed with the verbatim message and no state mutation
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_fail_closed_on_a_missing_or_corrupt_poll_counter
        status: pass
    human_judgment: false
  - id: D5
    description: Phase 2 golden and invariant suites pass unchanged and no dedicated wait job was added
    requirement: PUB-02
    verification:
      - kind: command
        ref: php -d memory_limit=1G ./vendor/bin/pest PublishPathGoldenTest.php PublishInvariantsTest.php
        status: pass
      - kind: command
        ref: git diff --exit-code -- tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
        status: pass
    human_judgment: false
  - id: D6
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. Do not push or merge this branch.

duration: 24min
completed: 2026-11-30
status: complete
---

# Phase 03 Plan 03: Bounded Wait Re-release Summary

**PostSyncer waits now free the queue worker via a narrow signal, a row-backed poll counter and a 12-poll uncertain cap, with no client sleep and no publish_state flip**

## Performance

- **Duration:** 24 min
- **Started:** 2026-11-30T20:37:08Z
- **Completed:** 2026-11-30T21:01:24Z
- **Tasks:** 2 of 2
- **Files modified:** 11 source/test files (plus this summary and planning state)

## Accomplishments

- Added `PublishWaitException` with a readonly `delaySeconds`, optional slot/reason and no contract binding; a wait is not a publish outcome.
- Cut `PostsyncerClient` timeouts from 300s to 30s (API) and 60s (media download). A throttle 429 emits its raw `provider_http` outcome plus a surfaced-wait event, then throws `PublishWaitException` with `retryDelaySecondsFor(Retry-After)`; bucket exhaustion throws the same narrow signal. No `Sleep::for()` remains, and no in-client 429 resend. The sync job class (zero wait budget) keeps its retryable `PostsyncerException` contract so `SyncScheduledPostsAction` stays zero-wait.
- Added `PublishState::incrementPollAttempt()` and `markCheckpointUncertain()` with one `DB::transaction`, `lockForUpdate()`, verbatim D-05 fail-closed validation and no subject write. The cap is pinned at `POLL_ATTEMPT_CAP = 12` with a 30-second interval; a 13th poll marks only the group row `uncertain`.
- Wired `PublishPostAction`'s wait catch to advance the counter, record a correlated retry with the worker attempt and delay, and rethrow below the cap. At the cap it records one `outcome` event and returns without rethrow or finalize; no automatic reconcile call. `PublishPostJob` catches the signal and calls `$this->release($exception->delaySeconds)` with `tries = 20` and the byte-unchanged `[10, 60, 300]` backoff.
- Fixed the same-run resume fence: a re-released job carries the original payload, so `claimPost()` and `prepareProgress()` now authorize re-entry when the checkpoint row proves a wait is in progress for that run token, instead of failing as a duplicate or an unknown outcome.
- Added seven tracer/cap tests and adapted the legacy 429 characterization tests to the bounded-wait contract; the Phase 2 golden and invariant suites remain byte-unchanged.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end bounded wait** - `78b041e` (feat — narrow exception, client seams, row counter, job re-release, tracer test)
2. **Task 2: Authoritative cap and uncertain outcome** - `a536ec5` (test — four boundary/correlation tests)

**Plan metadata:** recorded in the final docs commit with STATE.md and ROADMAP.md.

## Verification

- `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Jobs/PublishWaitRereleaseTest.php` — 7 passed, 38 assertions.
- Cap filter `--filter='poll_cap|uncertain|fail_closed'` — 4 passed, 22 assertions.
- Tracer filter `--filter=tracer_provider_wait` — 1 passed, 7 assertions.
- `PublishPathGoldenTest.php` + `PublishInvariantsTest.php` — 19 passed, 312 assertions; both files byte-unchanged (`git diff --exit-code` clean).
- `PublishPostActionTest.php` — 56 passed, 287 assertions; job/client/instrumentation/bucket/sync suites — 80 of 81 passed (the one error is the pre-existing Windows `proc_open(/dev/null)` failure).
- Full `php -d memory_limit=1G ./vendor/bin/pest` — 1712 of 1716 passed. The only failures are the three known Windows-environment errors (two `symlink(): Permission denied`, one `/dev/null` proc_open) logged in `deferred-items.md`, plus one `PostsyncerOffTest` timestamp flake that passes on rerun.
- `./vendor/bin/pint --test --dirty` — passed; `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — 0 errors.
- Source checks: no `Sleep::for()` in `PostsyncerClient`, no `WaitForPublishJob` class, cap constant is 12, `$backoff` remains `[10, 60, 300]`.
- Tracer feedback gate: re-ran Task 1's full `<verify>` after commit and passed end-to-end before Task 2 (interactive, automated-only verify mode).

## Files Created/Modified

- `app/Support/Postsyncer/PublishWaitException.php` — narrow retryable wait signal with whole-second delay.
- `app/Support/Postsyncer/PostsyncerClient.php` — short bounded calls, wait signalling, no sleep; sync contract preserved.
- `app/Support/Postsyncer/PublishState.php` — poll counter, cap, uncertain checkpoint, fail-closed validation, resume authorization.
- `app/Actions/Postsyncer/PublishPostAction.php` — wait catch, correlated retry/outcome events, same-run resume.
- `app/Jobs/PublishPostJob.php` — re-release catch, `tries = 20`.
- `tests/Unit/Jobs/PublishWaitRereleaseTest.php` — tracer, cap boundaries, fail-closed, correlation.
- Four existing test files updated to the bounded-wait contract (client, instrumentation, bucket, job).
- `tests/Unit/Actions/Postsyncer/PublishPostActionTest.php` — legacy 429 tests re-expressed as re-release/cap tests with seeded checkpoint rows.

## Decisions Made

- Kept the wait behind the existing `PostsyncerClientContract` and `forConfig()` seam; no new provider webhook, no new job class and no contract method change (D-08/D-10/D-13).
- Surfaced the delay from `retryDelaySecondsFor()` (whole-second floor at 1) without the old +2 padding or 60-second client cap, so the job re-releases with exactly the provider value.
- Used a dedicated `outcome` stage for the cap event rather than `finalize`, because D-11 forbids a public outcome flip.
- Kept the cap private (`pollAttemptCap()` accessor for tests), and pinned 30 seconds as `POLL_INTERVAL_SECONDS` documentation of the flagged assumption.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 2 - Missing critical functionality] Same-run re-release was fenced out**
- **Found during:** Task 1 full-suite verification
- **Issue:** `claimPost()` rejects a fresh-lease `running` post and `prepareProgress()` rejects a non-retryable current phase. A same-job re-release therefore never resumed: the publish stayed `running` or flipped uncertain as "previous worker lease expired".
- **Fix:** Added `PublishState::hasWaitingPollRow()` and used it at both gates to authorize re-entry when the row-backed counter proves this run is mid-poll. Rows in `uncertain` state are excluded, so the cap still settles the run.
- **Files modified:** `app/Actions/Postsyncer/PublishPostAction.php`, `app/Support/Postsyncer/PublishState.php`
- **Commit:** `78b041e`

**2. [Rule 2 - Missing critical functionality] Zero-wait sync contract preserved**
- **Found during:** Task 1 verification (`SyncScheduledPostsActionTest`)
- **Issue:** Converting every 429 to `PublishWaitException` changed the sync job class, which expects a retryable `PostsyncerException` to stop its run with zero wait.
- **Fix:** Gated the new wait signal on the positive publish bucket discriminator; sync (zero) keeps `PostsyncerException` for both throttle responses and bucket exhaustion.
- **Files modified:** `app/Support/Postsyncer/PostsyncerClient.php`
- **Commit:** `78b041e`

**3. [Rule 1 - Bug] Canonical verification swallowed the wait signal**
- **Found during:** Task 1 full-suite verification
- **Issue:** `verifyCreatedPost()` caught `Throwable`, so a throttled canonical lookup was converted to an uncertain terminal error instead of re-releasing the job.
- **Fix:** Added a `PublishWaitException` catch that rethrows before the generic handler.
- **Files modified:** `app/Actions/Postsyncer/PublishPostAction.php`
- **Commit:** `78b041e`

**4. [Rule 1 - Test contract update] Legacy 429 tests encoded the removed sleep loop**
- **Found during:** Task 1 verification
- **Issue:** `PostsyncerClientTest`, `PostsyncerClientInstrumentationTest`, `PostsyncerClientBucketTest` and `PublishPostActionTest` asserted in-client `Sleep::` sequences and resend counts that D-14 explicitly replaces.
- **Fix:** Re-expressed them around the surfaced wait, no-sleep and re-release semantics, seeding checkpoint rows where the Action-level counter is exercised. Golden and invariant files were not touched.
- **Commits:** `78b041e`

### TDD Note

Task 2 carried `tdd="true"` but its production behavior was already present in Task 1's tracer slice (`incrementPollAttempt`, cap, `markCheckpointUncertain`, outcome event), because the Action could not compile without those seams. Per the fail-fast rule this was investigated rather than fabricated as a failing RED: the genuine RED found was a test-fixture defect (a `smallint` column cannot store the string `"corrupt"`), fixed by using `-1`. Task 2 therefore produced a test-only commit (`a536ec5`); the plan is `type: execute`, so the plan-level `type: tdd` gate sequence does not apply.

---

**Total deviations:** 4 auto-fixed (3 Rule 1/2 source corrections + 1 required test-contract update). **Impact on plan:** no scope creep or deferred requirement; all changes are required for a bounded wait to actually resume and for the untouched sync contract to survive.

## Known Limitations

- The JSON checkpoint deliberately resets `current.media_ids` before a create, so a re-release re-uploads media and re-issues the create for that group. This is the pre-existing resume granularity that per-group fan-out (03-04) is designed to replace; it does not affect the bounded-wait, cap or public-state guarantees proven here. Video and SocialReins bounded-wait parity remains in 03-06.

## Issues Encountered

- The Windows test environment still has the three pre-existing failures carried in `deferred-items.md` (two symlink permission errors, one `/dev/null` proc_open). They are unrelated to this plan and were not fixed.
- One `PostsyncerOffTest` timestamp assertion flaked by one second in a full run and passed immediately on rerun; no source change was made.
- PHP startup emits harmless `pdo_firebird` and SNMP MIB warnings on Windows; stderr was redirected so exit codes came from the real test process.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-02 is implemented and test-proven on the PostSyncer path: the worker is free between polls, the cap is row-backed and both sides are tested, and a capped wait is an operator-reconciled uncertain checkpoint with no public flip.
- Process reminder: every publish-path PR (including this one) must wait for Harun's explicit in-chat go before squash-merge; do not push or merge from this execution.

## Self-Check: PASSED

- Created files verified on disk: `PublishWaitException.php`, `PublishWaitRereleaseTest.php`, this SUMMARY.
- Both task commits (`78b041e`, `a536ec5`) verified as ancestors of HEAD.
- No stub/TODO/FIXME patterns in changed source files; no new threat surface outside T-3-02/T-3-08 (all events go through `PublishEventRecorder` with an ids/status/delay whitelist).
