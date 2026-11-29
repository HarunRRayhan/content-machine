---
phase: 01-publish-observability-monitoring
plan: 08
subsystem: observability
tags: [laravel, pest, publish-events, queue-exhaustion, watchdog, telegram-outbox, postgresql]

# Dependency graph
requires:
  - phase: 01-publish-observability-monitoring
    provides: "PublishEventRecorder seam + finalize stage vocabulary (01-01), post/video instrumentation (01-02), watchdog conditions (01-03), live success-rate aggregate (01-05)"
provides:
  - "One terminal finalize(outcome: 'failed') publish_event emitted by PublishPostJob::failed() after its ownership transaction commits, with workspace/content/run/operation/job correlation"
  - "Same-run dedup guard so repeated failed() calls and stale/SocialReins-handoff runs emit nothing"
  - "End-to-end proof that a retry-exhausted publish lands in the success-rate failure bucket and queues exactly one watchdog:exhausted outbox alert"
affects: [OBS-01, OBS-02, OBS-03, roadmap SC 2, roadmap SC 3, WR-03 closure]

# Actuals — chars/4 over the realized diff (same scale as the plan estimate)
actuals:
  tokens: 4337
  tasks: 3
  commits: 3

# Tech tracking
tech-stack:
  added: []
  patterns:
    - "Emit terminal publish observation outside the ownership transaction (D-07), via a single swappable recorder seam (D-06)"
    - "Idempotent terminal events via a publishable+stage+run_token existence guard"

key-files:
  created:
    - tests/Feature/PublishExhaustionObservabilityTest.php
  modified:
    - app/Jobs/PublishPostJob.php
    - tests/Unit/Jobs/PublishPostJobTest.php
    - tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php
    - tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php

key-decisions:
  - "The terminal event belongs in the job's failed() hook, not the action's catch: only that hook knows every queue try was exhausted, and the action-level deterministic/uncertain finalize already covers its own terminal cases."
  - "Capture terminal context by reference inside the existing lock transaction, then resolve the recorder and write after the transaction returns — no recorder work inside a DB transaction (D-07)."
  - "Dedup on publishable type + id + stage + run_token; the same guard prevents repeated failed() calls and any action-level deterministic finalize from being doubled."
  - "No new Action class, DTO, model, consumer change, or package: this is instrumentation through the existing recorder seam, not a new business operation (CLAUDE.md rules 1/4)."
  - "PHPStan level 7 types $this->artisan() as PendingCommand|int, so the end-to-end test asserts Artisan::call()'s int exit code instead of chaining assertExitCode() — same command, same proof, no suppression."

patterns-established:
  - "Terminal publish events are owned by the last actor that knows the run outcome; retry events stay at the retrying actor."
  - "A retryable rethrow has no action-level finalize; its terminal twin is emitted by the job hook after tries exhaust."

requirements-completed: [OBS-01, OBS-02, OBS-03]

# Coverage metadata — all deliverables are automation-proven
coverage:
  - id: D1
    description: "Exhausted publish emits exactly one correlated finalize(failed) row after the job ownership transaction commits"
    requirement: OBS-01
    verification:
      - kind: unit
        ref: "tests/Unit/Jobs/PublishPostJobTest.php#test_failed_job_emits_one_finalize_failed_event_after_commit"
        status: pass
    human_judgment: false
  - id: D2
    description: "Stale or superseded runs emit no terminal event"
    requirement: OBS-01
    verification:
      - kind: unit
        ref: "tests/Unit/Jobs/PublishPostJobTest.php#test_stale_failed_job_emits_no_finalize_event"
        status: pass
    human_judgment: false
  - id: D3
    description: "Retryable rethrow still has no action-level finalize; terminal twin owned by the job hook"
    requirement: OBS-01
    verification:
      - kind: unit
        ref: "tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php#test_transient_media_failure_emits_retry_event_before_rethrow"
        status: pass
    human_judgment: false
  - id: D4
    description: "A retry-exhausted publish counts as one failed attempt in the success-rate denominator"
    requirement: OBS-03
    verification:
      - kind: unit
        ref: "tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php#test_a_retry_exhausted_publish_counts_as_one_failed_attempt"
        status: pass
    human_judgment: false
  - id: D5
    description: "End-to-end: job exhaustion -> terminal row -> failed count -> exactly one exhausted watchdog outbox alert"
    requirement: OBS-02
    verification:
      - kind: e2e
        ref: "tests/Feature/PublishExhaustionObservabilityTest.php#test_exhausted_publish_emits_terminal_event_counts_as_failed_and_alerts_the_operator"
        status: pass
    human_judgment: false

# Metrics
duration: 6min
completed: 2026-11-29
status: complete
---

# Phase 01 Plan 08: Retry-Exhaustion Terminal Event Summary

**Retry-exhausted post publishes now emit a correlated terminal finalize(failed) from PublishPostJob::failed(), feeding the success-rate failure bucket and the watchdog's exhausted alert**

## Performance

- **Duration:** 6 min
- **Started:** 2026-11-29T10:08:30Z
- **Completed:** 2026-11-29T10:14:12Z
- **Tasks:** 3 of 3
- **Files modified:** 5 (1 created, 4 modified)

## Accomplishments

- `PublishPostJob::failed()` captures owned terminal context (workspace, publishable, run token, operation id, claim-based duration) inside its existing lock transaction and emits exactly one `finalize(outcome: 'failed')` through `PublishEventRecorder` after that transaction commits.
- A `publishable + stage + run_token` existence check makes repeated `failed()` calls idempotent; every early ownership return (stale run, wrong lease, succeeded, SocialReins handoff) leaves no terminal row.
- Proved downstream consumption: the new row enters `BuildPublishObservabilityAction`'s failure bucket (`attempts=1, failed=1, rate=0`) and the watchdog's exhausted condition, queueing exactly one `watchdog:exhausted:post:` outbox alert.
- Publish behavior is byte-unchanged in intent: tries/backoff, rethrow, publish_state transitions, Telegram request state, and `report()` all remain as before; only observation was added.
- Consumer files `BuildPublishObservabilityAction.php` and `PublishWatchdogCommand.php` are byte-unchanged against the plan baseline (`git diff 944b7bf..HEAD` on both is empty).

## Task Commits

Each task was committed atomically:

1. **Task 1: Emit terminal finalize(failed) at job exhaustion** - `1f43e92` (fix)
2. **Task 2: Job/action tests — one terminal row, correct correlation, no duplicates** - `2d28d63` (test)
3. **Task 3: Prove downstream consumption — failed count and exhausted watchdog alert** - `35311c3` (test)

**Plan metadata:** not created — the orchestrator owns tracking-file writes (STATE.md / ROADMAP.md / REQUIREMENTS.md) for this plan.

## Verification

Targeted downstream consumption proof (four-file Pest scope, disposable PostgreSQL `gsd-testing-pg` on 127.0.0.1:5544, inline `DB_*` overrides):

```
{"tool":"pest","result":"passed","tests":26,"passed":26,"assertions":190,"duration_ms":2449}
```

End-to-end feature test alone (failed count + exhausted watchdog alert):

```
{"tool":"pest","result":"passed","tests":1,"passed":1,"assertions":11,"duration_ms":1024}
```

Static gates:

```
{"tool":"pint","result":"passed"}
{"tool":"phpstan","result":"passed","errors":0}
```

`phpstan analyse --memory-limit=1G` was run on `app/Jobs/PublishPostJob.php` and `tests/Feature/PublishExhaustionObservabilityTest.php`; `pint --test` on the production file and the BuildObservability/feature tests. No skips, no TODOs in the changed files. The full suite was deliberately not used as the acceptance criterion: three known Windows-platform-only failures (two symlink, one proc_open(/dev/null)) are out of scope.

## Files Created/Modified

- `app/Jobs/PublishPostJob.php` - captures terminal context in `failed()`'s transaction and records one guarded `finalize(failed)` after commit via a swappable recorder seam.
- `tests/Unit/Jobs/PublishPostJobTest.php` - exactly-one terminal row, full correlation, nullable job id, duration, repeated-`failed()` dedup, and stale-run silence.
- `tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php` - explicit zero-finalize assertion on the retryable rethrow with a WR-03 clarification comment.
- `tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php` - retry-then-finalize(failed) counts as one failed attempt at a 0% rate.
- `tests/Feature/PublishExhaustionObservabilityTest.php` - new end-to-end exhaustion → terminal row → failed count → one exhausted outbox alert proof with the production-parity Telegram fixture.

## Decisions Made

- Terminal emission belongs in the job hook, not the action catch; no publish behavior or consumer change.
- No new Action/DTO/package: instrumentation only, through the one recorder seam (CLAUDE.md rules 1/2/4).
- `Artisan::call()` + `assertSame(0, ...)` in the feature test satisfies PHPStan level 7 (the fluent `artisan()` chain is `PendingCommand|int` in this framework version) without suppression.
- Tracking writes were left to the orchestrator per the dispatch scope limits.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] PHPStan level 7 rejected the fluent artisan assertion in the new feature test**
- **Found during:** Task 3 (Prove downstream consumption)
- **Issue:** `$this->artisan('postsyncer:watchdog')->assertExitCode(0)` produced `Cannot call method assertExitCode() on Illuminate\Testing\PendingCommand|int` (`method.nonObject`) at Larastan level 7.
- **Fix:** Used `$this->assertSame(0, Artisan::call('postsyncer:watchdog'))` — the same command with a direct int exit-code assertion; no ignore comment, baseline, or cast.
- **Files modified:** `tests/Feature/PublishExhaustionObservabilityTest.php`
- **Verification:** `phpstan analyse --memory-limit=1G --no-progress app/Jobs/PublishPostJob.php tests/Feature/PublishExhaustionObservabilityTest.php` → `{"tool":"phpstan","result":"passed","errors":0}`
- **Committed in:** `35311c3` (Task 3 commit)

---

**Total deviations:** 1 auto-fixed (1 blocking). **Impact on plan:** static-analysis-only adjustment; no behavior change and no scope creep.

## Issues Encountered

- The local `.env` points the test DB at 127.0.0.1:5432 with failing password auth; all Pest runs used inline `DB_*` overrides to the disposable `gsd-testing-pg` container on port 5544 (per the dispatch notes). `.env` was not read or modified.
- Every PHP binary invocation on this Windows machine emits harmless `pdo_firebird` / SNMP MIB startup warnings on stderr; each gate still reported `result: passed` with exit 0.
- No skipped tests and no unrun verification; no stubs, TODOs, or placeholders in the changed files. No new network endpoint, auth path, file access pattern, or schema change (no threat flags).

## User Setup Required

None - no external service configuration required. (Local test DB: disposable `postgres:17` container `gsd-testing-pg` on 127.0.0.1:5544.)

## Next Phase Readiness

- WR-03 is closed: retry-exhausted publishes have a terminal event, are counted in the success-rate failure bucket, and alert the operator through the existing outbox.
- OBS-01/OBS-02/OBS-03 and roadmap SC 2/SC 3 figures now include the previously invisible permanently failed publishes; no dashboard or watchdog code change was needed.
- Publish behavior, replay semantics, and retention are unchanged; the change is observation-only.

## Self-Check: PASSED

- Verified present: `app/Jobs/PublishPostJob.php`, `tests/Unit/Jobs/PublishPostJobTest.php`, `tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php`, `tests/Unit/Actions/Observability/BuildPublishObservabilityActionTest.php`, `tests/Feature/PublishExhaustionObservabilityTest.php`
- Verified commits reachable from HEAD: `1f43e92` (Task 1), `2d28d63` (Task 2), `35311c3` (Task 3)
- Verified consumer files byte-unchanged: `app/Actions/Observability/BuildPublishObservabilityAction.php`, `app/Console/Commands/PublishWatchdogCommand.php`
- Verified measured metrics: `plan_head_before: 944b7bf6f3b7d7c4362c3ced09033f3c045bcbde`, `plan_head_after: 35311c3ba881da0292753196c217ae49cb6b446e`, `commits: 3`

---
*Phase: 01-publish-observability-monitoring*
*Completed: 2026-11-29*
