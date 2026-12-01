---
phase: 03-publish-progress-throughput
plan: 06
subsystem: publish-throughput
tags: [bounded-wait, video, socialreins, webhook-first, poll-cap, 429, job-rerelease, queue, pest]

requires:
  - phase: 03-publish-progress-throughput
    provides: publish_groups table with poll_attempt column and PublishState checkpoints from 03-01
  - phase: 03-publish-progress-throughput
    provides: in-client publish/sync buckets and retryDelaySecondsFor from 03-02
  - phase: 03-publish-progress-throughput
    provides: PublishWaitException, row-backed 12-poll cap and same-job release seam from 03-03
provides:
  - Video bounded wait with the same 12-poll cap, same-job release and no lease writes
  - SocialReins webhook-first bounded 429 fallback with no client sleep and no duplicate public group
  - Monotonic merge of polled snapshots through SocialreinsResults so a stale poll cannot beat a newer webhook
  - Worker attempt passed through the unchanged SocialreinsClientContract::forLanguage() seam
affects:
  - 03-07-publish-video-fanout-parity
  - phase verification (PUB-02)

actuals:
  tokens: 9021
  tasks: 2
  commits: 2
  plan_head_before: 796733e6363af43890ff51923f5ac326c1105b16
  plan_head_after: 56da1ed87b3970cf03281c5806551b7fde510769

tech-stack:
  added: []
  patterns:
    - Narrow PublishWaitException crosses client -> Action -> job; the job owns release($delay) and never sleeps
    - Authoritative poll counter stays on the publish_groups row because release() re-pushes the original payload
    - Webhook settlement is authoritative; a bounded poll merges through SocialreinsResults::mutateResults() precedence

key-files:
  created:
    - (no new files; 03-06 extends existing files)
  modified:
    - app/Actions/Postsyncer/PublishVideoAction.php
    - app/Jobs/PublishVideoJob.php
    - app/Actions/Socialreins/PublishToSocialreinsAction.php
    - app/Jobs/PublishSocialreinsJob.php
    - app/Support/Socialreins/SocialreinsClient.php
    - tests/Unit/Jobs/PublishWaitRereleaseTest.php
    - tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php

key-decisions:
  - "Video mirrors the 03-03 PostSyncer wait catch but keeps its no-lease asymmetry: no publish_claimed_at/publish_lease_id writes, startRun() not claimPost(), and the run token is the only fence (D-10/D-20)."
  - "PublishVideoJob::$tries raised to 20 with the [10, 60, 300] backoff byte-unchanged but never used as a poll schedule; the 12-poll application cap governs (D-10)."
  - "SocialReins settlement stays webhook-first through the unchanged signed ApplySocialreinsWebhookAction; a bounded poll is only a missed-webhook fallback and merges via mutateResults() so a late older snapshot cannot overwrite a newer webhook (D-09, Pitfall 9)."
  - "PublishSocialreinsJob raises tries from 1 to 6 with the existing delay helper, passes the worker attempt through the unchanged forLanguage() contract, and keeps its WithoutOverlapping key byte-unchanged; no new job class (D-13/D-14)."
  - "Bucket exhaustion surfaces a retryable PublishWaitException with the helper delay; no Sleep::for(), no results assignment, and the zero-wait sync discriminator keeps its original SocialreinsException contract."

patterns-established:
  - "Video/post bounded-wait parity: identical PublishWaitException catch, incrementPollAttempt and poll-13 uncertain branch with the subject's publish_state untouched"
  - "Webhook-first fallback: signed webhook remains settlement authority; all merged snapshots flow through monotonic SocialreinsResults precedence"

requirements-completed: [PUB-02]

coverage:
  - id: D1
    description: A video provider wait releases the same job once with the surfaced 30s delay, advances the video group poll counter, emits one correlated retry event and writes no lease column
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_video_wait_releases_same_job
        status: pass
    human_judgment: false
  - id: D2
    description: Video poll 12 still releases; poll 13 marks only the group row uncertain, leaves the Video publish_state byte-identical and emits exactly one correlated, credential-free outcome event
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_video_wait_hits_same_cap
        status: pass
    human_judgment: false
  - id: D3
    description: SocialReins publish bucket exhaustion surfaces a narrow retryable wait with no worker sleep, no results write and no second public group; the zero-wait sync class keeps its original exception contract
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_socialreins_bucket_wait_surfaces_without_sleep
        status: pass
      - kind: unit
        ref: tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php
        status: pass
    human_judgment: false
  - id: D4
    description: A late older polled snapshot merged after a newer webhook settlement does not overwrite the webhook result and creates no second public group
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_socialreins_fallback_does_not_overwrite_webhook
        status: pass
    human_judgment: false
  - id: D5
    description: The SocialReins job passes the worker attempt through the unchanged contract and re-releases the same job with the provider delay while keeping its overlap key and 6-try allowance
    requirement: PUB-02
    verification:
      - kind: unit
        ref: tests/Unit/Jobs/PublishWaitRereleaseTest.php#test_socialreins_job_passes_attempt_and_releases_wait
        status: pass
    human_judgment: false
  - id: D6
    description: Phase 2 golden and invariant suites stay byte-unchanged and green; no Sleep::for(), no dedicated wait job, and webhook action/contract unchanged
    requirement: PUB-02
    verification:
      - kind: command
        ref: php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
        status: pass
      - kind: command
        ref: git diff --name-only 796733e..HEAD -- <golden/invariant/webhook/contract files>
        status: pass
    human_judgment: false
  - id: D7
    description: Every publish-path PR waits for Harun's explicit in-chat go before merge
    verification: []
    human_judgment: true
    rationale: Process gate in CLAUDE.md; cannot be proven by a local test. Do not push or merge this branch from execution.

duration: ~26h wall-clock (quota-interrupted across two sessions); <1h active execution
completed: 2026-12-02
status: complete
---

# Phase 03 Plan 06: Publish Wait Parity Summary

**Video and SocialReins now share the bounded-wait seam: same-job re-release with the provider delay, a row-backed 12/13 poll cap on video, and a webhook-first SocialReins 429 fallback that merges through monotonic result precedence**

## Performance

- **Duration:** ~26h wall-clock (quota-interrupted across two sessions); <1h active execution
- **Started:** 2026-11-30T21:30:49+06:00 (Task 1 commit)
- **Completed:** 2026-12-02
- **Tasks:** 2 of 2
- **Files modified:** 7 source/test files

## Accomplishments

- Mirrored the 03-03 PostSyncer wait catch in `PublishVideoAction::handle()`: a `PublishWaitException` advances the video group's `poll_attempt`, records a correlated retry, and rethrows so the job owns the release. `PublishVideoJob` catches it and calls `$this->release($delay)` with `tries = 20`; the `[10, 60, 300]` backoff stays byte-unchanged and unused as a schedule. Video writes no lease column and keeps `startRun()`, so its no-lease asymmetry survives (D-10/D-20).
- Wired the video 12/13 cap: poll 12 still releases; poll 13 marks only the group row `uncertain`, leaves the Video subject's `publish_state` untouched, and emits exactly one credential-free outcome event with job/content/operation/run correlation.
- Relaxed `SocialreinsClient`'s publish-path status surface so bucket exhaustion throws a narrow `PublishWaitException` with the 03-02 delay-helper value instead of sleeping; the zero-wait sync discriminator keeps its original `SocialreinsException` 429 contract (D-14).
- `PublishSocialreinsJob` now passes the worker attempt through the unchanged `forLanguage()` contract to the bounded reconcile fallback, gets a 6-try allowance from the existing delay helper, and re-releases the same job with the provider delay. Its `WithoutOverlapping` key and `ApplySocialreinsWebhookAction` are byte-unchanged; no new job class was added.
- The fallback merges polled snapshots through `SocialreinsResults::mutateResults()` precedence, so a late older snapshot cannot overwrite a newer signed-webhook result and no second public group is created after settlement (D-09, Pitfall 9).

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end video bounded wait** - `2f3ea91` (feat — video Action/job wait catch, tries=20, video tracer + cap tests)
2. **Task 2: SocialReins webhook-first bounded 429 fallback** - `56da1ed` (feat — client wait surface, job attempt pass-through, bucket/no-sleep + webhook-precedence tests)

**Plan metadata:** `6755666` (docs: complete plan; tracking updates follow in `docs(03-06): update tracking for plan completion`)

_Task 2 was a TDD task; its production behavior and tests were committed together in the interrupted run before the quota pause._

## Verification

- `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Jobs/PublishWaitRereleaseTest.php` — **12 passed, 90 assertions** (exit 0).
- `--filter='video_wait'` — **2 passed, 33 assertions** (exit 0) — Task 1 `<done>`.
- `PublishPathGoldenTest.php` + `PublishInvariantsTest.php` — **19 passed, 312 assertions** (exit 0); both files byte-unchanged since the plan base.
- `SocialreinsClientBucketTest.php` — **5 passed, 91 assertions** (exit 0).
- `./vendor/bin/pint --test` — passed (exit 0); `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` — **0 errors** (exit 0).
- Source checks: `Sleep::for()` count in both provider clients is 0; no `*Wait*` job class exists; `PublishVideoJob::$tries = 20` with unchanged `[10, 60, 300]`; `PublishSocialreinsJob::$tries = 6` with unchanged overlap key; `ApplySocialreinsWebhookAction` and `SocialreinsClientContract` byte-unchanged.

## Files Created/Modified

- `app/Actions/Postsyncer/PublishVideoAction.php` — retryable-wait catch that increments the video group counter and rethrows; no lease writes.
- `app/Jobs/PublishVideoJob.php` — `PublishWaitException` release catch, `tries = 20`, unchanged backoff.
- `app/Actions/Socialreins/PublishToSocialreinsAction.php` — bounded reconcile fallback and correlated wait events.
- `app/Jobs/PublishSocialreinsJob.php` — attempt pass-through, 6-try allowance, same-job wait release.
- `app/Support/Socialreins/SocialreinsClient.php` — short bounded status call that surfaces a retryable wait instead of sleeping.
- `tests/Unit/Jobs/PublishWaitRereleaseTest.php` — video tracer/cap twins and SocialReins webhook-precedence, bucket/no-sleep and attempt-pass-through tests.
- `tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php` — bucket test adapted to the surfaced-wait contract.

## Decisions Made

- Used the existing `PublishWaitException` and `PublishState` seams from 03-03 unchanged; video parity is additive and preserves the no-lease asymmetry (D-10/D-20).
- Kept the SocialReins signed webhook as the sole settlement authority and routed every polled snapshot through `SocialreinsResults::mutateResults()` so precedence, not arrival order, decides (D-09).
- No new contract method, no new job class, no public `publish_state` flip on cap, and no client sleep anywhere on either path (D-08/D-11/D-13/D-14).

## Deviations from Plan

### Scope deviation from the interrupted run

**1. [Scope] Commit `56da1ed` swept unrelated pre-existing working-tree files into the Task 2 commit**
- **Found during:** close-out verification of plan 03-06 after the quota interruption.
- **Issue:** The interrupted run staged the whole working tree for Task 2, so `56da1ed` includes files outside this plan's scope: `.planning/config.json` (workflow flag), three `.planning/research/.cache/*.json` cache entries, `.planning/ui-reviews/.gitignore` plus dated console logs, eight `.playwright-mcp/*.yml` page snapshots, and `composer.json` / `composer.lock` (a `sentry/sentry-laravel` constraint relaxation from `^4.31.0` to `^4.31`).
- **Fix:** None applied by this close-out — these were pre-existing working-tree files recorded as a deviation, not work to redo. They were left byte-identical and untouched; no history rewrite, revert, or re-staging was performed.
- **Verification:** `git status --short` is clean; no plan-scoped file was altered during close-out.
- **Committed in:** `56da1ed` (pre-existing; not modified here).

---

**Total deviations:** 1 scope deviation (from the interrupted run). **Impact on plan:** no functional impact — the extra files are local tooling/config artifacts; all plan-scoped code and tests are correct and green. Not reverted to preserve commit history.

## Issues Encountered

- The PostgreSQL test container `gsd-testing-pg` had exited (status 255), so the first verification run failed with `connection refused` on `127.0.0.1:5544` for all 12 tests. Restarted the existing container (postgres:17, database `testing`, user `postgres`, port 5544) and confirmed `pg_isready`; every suite then passed. No code change was needed.
- Harmless PHP startup warnings on Windows (pdo_firebird/SNMP) were redirected to stderr; real Pest/Pint/PHPStan exit codes are all 0.

## Known Stubs

None - no stub, TODO, FIXME, placeholder or empty-data pattern exists in the changed files.

## User Setup Required

None - no external service configuration required.

## Next Phase Readiness

- PUB-02 is complete on all three publish paths: PostSyncer, video and SocialReins free the worker between polls, share the row-backed 12/13 cap where applicable, and keep webhook-first settlement on SocialReins with no public state flip or duplicate group.
- Process reminder: every publish-path PR (including this one) must wait for Harun's explicit in-chat go before squash-merge; do not push or merge this branch from execution.
- Remaining phase work: 03-05 (fan-out concurrency) and 03-07 (video fan-out parity) are unaffected by this plan.

## Self-Check: PASSED

- All 7 created/modified source/test files verified on disk.
- Both task commits (`2f3ea91`, `56da1ed`) verified as ancestors of HEAD; measured commit count is 2 from the persisted plan head ledger.
- Golden/invariant suites, `ApplySocialreinsWebhookAction` and `SocialreinsClientContract` confirmed byte-unchanged since the plan base; no new threat surface outside T-3-11/T-3-12/T-3-SC.

---
*Phase: 03-publish-progress-throughput*
*Completed: 2026-12-02*
