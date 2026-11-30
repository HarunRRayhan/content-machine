---
phase: 03-publish-progress-throughput
plan: 02
subsystem: publish-throughput
tags: [rate-limit, buckets, cache, postsyncer, socialreins, pest, tracer]

requires:
  - phase: 02-publish-path-decomposition
    provides: Provider client contracts, forConfig/forLanguage derivation seams and permanent golden/invariant suites
  - phase: 03-publish-progress-throughput
    provides: publish_groups table and PublishState dual-write from plan 03-01
provides:
  - Global cache-backed publish/sync buckets inside PostsyncerClient (36/24 split, 60s fixed window, atomic lock)
  - retryDelaySecondsFor whole-second Retry-After floor on both provider clients
  - Bucket exhaustion as a retryable 429 wait signal with no worker sleep
  - The same two-bucket discipline inside SocialreinsClient behind the unchanged contract
  - Tracer, isolation, rollover, contract and results-safety Pest coverage
affects:
  - 03-03-publish-wait-rerelease
  - 03-04-publish-fanout

actuals:
  tokens: 8002
  tasks: 3
  commits: 3

tech-stack:
  added: []
  patterns:
    - Private cache-backed counters with Cache::lock() check-and-increment inside the existing provider clients
    - Carbon-derived fixed 60-second window so rollover is deterministic under a frozen test clock
    - Retryable wait signalled by an exception carrying a typed delay; the queue job re-releases later (03-03)

key-files:
  created:
    - tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php
    - tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php
  modified:
    - app/Support/Postsyncer/PostsyncerClient.php
    - tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php
    - app/Support/Socialreins/SocialreinsClient.php
    - app/Support/Socialreins/SocialreinsClientFactory.php
    - app/Support/Socialreins/SocialreinsException.php

key-decisions:
  - Bucket keys are the literal strings postsyncer:publish/:sync and socialreins:publish/:sync, keyed only by provider and job class; no workspace id, credential or language token (D-15, T-3-07).
  - Publish gets 36 of the documented 60 requests/minute and sync 24, so a sync burst can never spend the reserved publish share (D-12).
  - Counters live in the app cache behind the Phase 2 contracts with an atomic lock; no ProviderRateLimiter class, Laravel named limiter, contract method or Action change (D-13).
  - A spent bucket raises a retryable 429 carrying a whole-second delay; no Sleep::for() and no fixed Laravel backoff schedule were added (D-14).
  - The SocialReins job-class discriminator is an optional trailing constructor parameter propagated by forLanguage(), keeping every direct new(...) site and the container source-compatible.

requirements-completed: [PUB-03]

coverage:
  - id: D1
    description: PostsyncerClient holds exactly two global cache-backed buckets with a 36/24 reserved split and atomic check-and-increment
    requirement: PUB-03
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php#tracer_publish_bucket_proceeds_at_limit_and_exposes_delay_over_limit
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php#test_bucket_keys_are_global_and_contain_no_workspace_or_credential
        status: pass
    human_judgment: false
  - id: D2
    description: Retry-After is floored at one second and a bucket wait never sleeps in the worker
    requirement: PUB-03
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php#test_over_limit_publish_call_surfaces_a_retryable_wait_without_a_worker_sleep
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php#test_socialreins_bucket_wait_floor_is_one_second_and_no_sleep
        status: pass
    human_judgment: false
  - id: D3
    description: A 24-request sync burst leaves all 36 publish slots available on both providers, with workspace-neutral keys and window rollover
    requirement: PUB-03
    verification:
      - kind: unit
        ref: tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php#test_sync_burst_does_not_reduce_publish_allowance
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php#test_socialreins_publish_reserve_is_not_consumed_by_sync_burst
        status: pass
    human_judgment: false
  - id: D4
    description: Sync action remains zero-wait at its 20-request cap; SocialReins contract and webhook results path are unchanged
    requirement: PUB-03
    verification:
      - kind: unit
        ref: tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php#test_sync_action_derives_zero_wait_client_unchanged
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php#test_socialreins_bucket_wait_does_not_write_results
        status: pass
      - kind: command
        ref: php -d memory_limit=1G ./vendor/bin/pest --filter='PublishPathGoldenTest|PublishInvariantsTest'
        status: pass
    human_judgment: false
  - id: D5
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. Do not push or merge this branch.

plan_head_before: 382fca89eabd3dcb925d359631319855530df53b
plan_head_after: 196596eea6f7e1c30fa0795e4caf9a53e4fbd3cb
duration: 13min
completed: 2026-11-30
status: complete
---

# Phase 03 Plan 02: Provider Rate-Limit Buckets Summary

**Global 36/24 publish/sync cache buckets inside both provider clients, with a floored Retry-After wait signal and no worker sleep**

## Performance

- **Duration:** 13 min
- **Started:** 2026-11-30T14:12:51Z
- **Completed:** 2026-11-30T14:25:52Z
- **Tasks:** 3 of 3
- **Files modified:** 5 source files + 2 test files created/modified (plus planning docs)

## Accomplishments

- Added two global, cache-backed counters to `PostsyncerClient` (`postsyncer:publish` 36, `postsyncer:sync` 24) with a `Cache::lock()`-guarded check-and-increment and a Carbon-derived fixed 60-second window; the key is selected solely by the existing `rateLimitWaitSeconds` discriminator (0 = sync).
- Added `reserveBucketSlot()` and `retryDelaySecondsFor()` (whole-second floor at 1) to `PostsyncerClient`. A spent bucket emits a `provider_http` event (status/path/waited seconds only) and throws a `PostsyncerException` with code 429, `retryable: true` and a typed `retryAfter`; `safeToRetry` stays false so the legacy in-client backoff loop rethrows instead of sleeping.
- Proved the reserve boundary with a frozen-clock tracer: 36th publish reservation succeeds, 37th fails, Retry-After 0 and 1 both floor to 1 second, and no sleep is performed. A publish call at the reserved limit still reaches the provider.
- Proved sync isolation: 24 sync slots exhaust without touching the 36 publish slots; a publish reservation succeeds while sync is exhausted; counters reset on window rollover; `SyncScheduledPostsAction` still stops at 20 requests with zero wait and no production-code change.
- Mirrored the same two buckets inside `SocialreinsClient` (`socialreins:publish`/`:sync`) behind the unchanged `SocialreinsClientContract`. An optional trailing constructor discriminator propagates through `forLanguage()`; exhaustion raises a typed retryable `SocialreinsException` (status 429) with no HTTP call, no sleep and no results assignment, keeping webhook-first settlement and `SocialreinsResults` untouched.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end publish reserve tracer** - `3f3bc74` (feat — in-client buckets, delay floor, retryable wait, tracer test)
2. **Task 2: Sync burst isolation and zero-wait sync** - `6baf5ef` (test — isolation, rollover, sync-action contract)
3. **Task 3: SocialReins bucket isolation** - `196596e` (feat — two buckets, typed wait signal, contract and results safety)

**Plan metadata commit:** recorded in the final docs commit with STATE.md and ROADMAP.md.

## Verification

- Tracer filter: `pest PostsyncerClientBucketTest.php --filter=tracer_publish_bucket` — 1 passed, 42 assertions.
- Plan three-file suite: 30 passed, 406 assertions.
- Golden/invariant suites (`--filter='PublishPathGoldenTest|PublishInvariantsTest'`): 19 passed, 312 assertions; both files byte-unchanged (`git diff --exit-code` clean).
- SocialReins feature/instrumentation + PostSyncer instrumentation + sync-action regression: 196 passed, 1069 assertions.
- `./vendor/bin/pint --test --dirty` — passed.
- `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — passed, 0 errors.
- Tracer feedback gate re-ran Task 1's full `<verify>` after its commit and passed end-to-end before expansion.
- Threat model T-3-03/T-3-07: atomic lock, global literal keys, no workspace/credential/token in keys or events, payload whitelist unchanged.

## Files Created/Modified

- `app/Support/Postsyncer/PostsyncerClient.php` — private buckets, `reserveBucketSlot()`, `retryDelaySecondsFor()`, wait signalling in `send()`.
- `tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php` — tracer, limit-proceeds, retryable-wait, workspace-neutral keys, sync isolation, rollover.
- `tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php` — zero-wait 20-request contract test.
- `app/Support/Socialreins/SocialreinsClient.php` — same two buckets, discriminator propagation, retryable wait in `send()`.
- `app/Support/Socialreins/SocialreinsClientFactory.php` — optional discriminator propagated, container construction unchanged.
- `app/Support/Socialreins/SocialreinsException.php` — optional typed `retryAfter` on the retryable wait signal.
- `tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php` — isolation, floor, global keys, contract reflection, results safety, group reads.

## Decisions Made

- Kept both counters inside the client classes behind the Phase 2 contracts (D-13); a new `ProviderRateLimiter`, Laravel named limiter, contract method or Action signature change was explicitly rejected.
- Chose a Carbon-derived fixed window over raw cache TTL so rollover is testable under a frozen clock and the existing multi-run sync tests keep working.
- Used the existing `PostsyncerException` retryable flags as the narrow wait signal; `safeToRetry: false` prevents the legacy in-worker sleep loop from re-engaging (03-03 will re-release the job).
- Added a typed `retryAfter` to `SocialreinsException` rather than smuggling the delay in a message, so the future re-release has a programmatic delay.
- Left `SyncScheduledPostsAction.php`, `SocialreinsResults.php`, the publish Actions and both Phase 2 golden/invariant suites byte-unchanged.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 2 - Missing critical functionality] Typed delay on the SocialReins wait signal**
- **Found during:** Task 3
- **Issue:** `SocialreinsException` had no field to carry a retry delay, so a bucket wait could only expose it in prose and the future job could not re-release with a typed value.
- **Fix:** Added an optional trailing `?int $retryAfter = null` promoted readonly property; existing constructor sites are source-compatible.
- **Files modified:** `app/Support/Socialreins/SocialreinsException.php`
- **Verification:** `test_socialreins_bucket_wait_does_not_write_results` asserts `retryAfter === 60`.
- **Commit:** `196596e`

**2. [Rule 2 - Missing critical functionality] Discriminator propagation through SocialReins derivation**
- **Found during:** Task 3
- **Issue:** `forLanguage()` returned a fresh client, so a sync/reconcile client would silently revert to the publish bucket after derivation.
- **Fix:** Added an optional trailing constructor discriminator to `SocialreinsClient` and `SocialreinsClientFactory`, propagated by both `forLanguage()` implementations. No contract signature changed.
- **Files modified:** `app/Support/Socialreins/SocialreinsClient.php`, `app/Support/Socialreins/SocialreinsClientFactory.php`
- **Verification:** `test_socialreins_buckets_are_global_and_do_not_change_contract` reflects the four contract parameters and `test_group_reads_still_work_through_for_language_with_fake_client` exercises derivation.
- **Commit:** `196596e`

### TDD Note

Task 2 carried `tdd="true"` but its tests passed on first run: Task 1's tracer slice had already implemented the two independent counters, discriminator and window rollover that Task 2 asks to verify. Per the TDD fail-fast rule this was investigated rather than treated as a failing RED; the production behavior was already present, so Task 2 produced a test-only commit (`6baf5ef`) with no GREEN commit. The plan is `type: execute`, so the plan-level `type: tdd` gate sequence does not apply.

---

**Total deviations:** 2 auto-added source-compatible supports (Rule 2). **Impact on plan:** No scope creep — both additions are required for the typed retryable wait and contract-preserving bucket selection; no deferred requirement.

## Issues Encountered

- Full `php -d memory_limit=1G ./vendor/bin/pest` run reported 1710/1713 passed with the same three pre-existing Windows-environment errors logged in `deferred-items.md` from 03-01 (two `symlink(): Permission denied`, one `proc_open(/dev/null)`); all are unrelated to this plan and were not fixed.
- PHP startup emits harmless `pdo_firebird` and SNMP MIB warnings on Windows; stderr was redirected so exit codes came from the real test process.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-03 is implemented and test-proven. Plan 03-03 can now convert the narrow wait signal into same-job re-release with the provider delay.
- Process reminder: every publish-path PR (including this one) must wait for Harun's explicit in-chat go before squash-merge; do not push or merge from this execution.

## Self-Check: PASSED

- All 8 created/modified files verified on disk, including the SUMMARY.
- All four commits verified as ancestors of HEAD (`3f3bc74`, `6baf5ef`, `196596e`, `c92debb`).
- No stub/TODO/FIXME/placeholder patterns in changed source files; no new threat surface outside T-3-03/T-3-07.
- `SyncScheduledPostsAction.php`, both publish Actions, `SocialreinsResults.php` and both Phase 2 golden/invariant suites are byte-unchanged.
