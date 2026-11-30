---
phase: 02-publish-path-decomposition
plan: 04
subsystem: architecture
tags: [laravel, pest, phpstan, postgresql, postsyncer, publish-state, extraction, path-aware, hash-equals]

requires:
  - phase: 02-01
    provides: "Permanent golden and invariant suites pinning post/video publish behavior before any state extraction"
  - phase: 02-03
    provides: "Constructor-injected provider contract seams on both publish Actions with direct-construction defaults"
provides:
  - "PublishState: one concrete path-aware collaborator owning the duplicate-delivery guard, lease/run-token checks, locked progress read-modify-write, staged fail-closed plan-hash comparison and post-transaction recorder emission"
  - "Both PublishPostAction and PublishVideoAction delegate shared publish-state logic to PublishState; video never runs a lease step"
  - "Every reconciliation plan-hash comparison routed through PublishState's single staged home pending Plan 05's PlanReconciler"
  - "PublishStateTest: 10 tests covering both post and video shapes, no-lease video proof, hash_equals matching, staged fail-closed messages and rollback-surviving emission"
affects: [02-publish-path-decomposition, 02-05]

actuals:
  tokens: 29599
  tasks: 3
  commits: 3
  plan_head_before: 404031302ce00b082d316f4ff7f896c9339f37d6
  plan_head_after: 313567937345c0e0e7d04a9ab853edde041610c4

tech-stack:
  added: []
  patterns:
    - "One path-aware concrete collaborator under app/Support/Postsyncer; branch on Post|Video internally, no adapters, no contract, no container binding (D-01/D-05/D-06/D-08)"
    - "Pure dependency-free helpers exposed as static methods so operator reconciliation entry points delegate without subject plumbing; state-changing operations keep constructor-injected config/workspace/recorder (D-04)"
    - "Progress RMW inside DB::transaction + lockForUpdate with lease checks only for Post; recorder calls only after the transaction returns (D-02/D-07)"
    - "Staged single-owner fail-closed hash comparison; Plan 05 relocates it to PlanReconciler without duplicating it"

key-files:
  created:
    - app/Support/Postsyncer/PublishState.php
    - tests/Unit/Support/Postsyncer/PublishStateTest.php
  modified:
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Actions/Postsyncer/PublishVideoAction.php

key-decisions:
  - "PublishState is a concrete final class built in handle() per D-04; the guard state is constructed from the publishable's workspace and rebuilt after claim so injected config always matches the run"
  - "Post lease conditions (publish_lease_id, publish_claimed_at, PublishPostJob::LEASE_SECONDS) stay inside the same locked transaction that writes publish_progress; the Video branch writes only publish_progress and never touches a lease column (Pitfall 1)"
  - "Run-token comparison remains hash_equals on the exact string; both verbatim fail-closed messages ('The post/video changed while... Retry requires a new publish plan.') are produced by the one staged PublishState check"
  - "planMetadata/canonicalJson/canonicalValue/groupKey/normalizeOptions stay byte-identical with the planners; the Action passes a zero-argument closure recomputing the current plan after PublishState's refresh so hashing keeps one owner (Open Question 2 resolved)"
  - "Pure helpers are static; the Actions retain one-line private forwarding methods so existing operator reconciliation call sites need no subject plumbing — all logic has exactly one home"
  - "Legacy missing-account repair still delegates to LegacyPublishProgress; no new repair routine was introduced"
  - "D-16 per-PR process gate still applies: this publish-path PR awaits Harun's explicit in-chat go before merge"

patterns-established:
  - "Thin-delegate migration: a shared collaborator owns behavior, old private methods become one-line forwarders, so call-site churn stays out of behavior-preserving extractions"
  - "Path-aware noun parameter for progress-shape message differences ('post' vs 'video') without duplicating validation logic"

requirements-completed: [ARCH-01, ARCH-02, ARCH-04]

coverage:
  - id: D1
    description: "One PublishState owns the duplicate guard, lease/run-token fencing, checkpoint RMW and recorder emission for both publish paths"
    requirement: ARCH-02
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTest.php — 10 passed, 41 assertions"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php — 6 passed, 37 assertions"
        status: pass
    human_judgment: false
  - id: D2
    description: "Video publishes without any lease step and post lease checks fire only for Post"
    requirement: ARCH-02
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTest.php#test_video_checkpoint_writes_only_progress_and_ignores_lease_arguments"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoActionTest.php — 36 passed, 206 assertions"
        status: pass
    human_judgment: false
  - id: D3
    description: "Fail-closed plan-hash check has one staged home and golden plan-drift plus named invariant scenarios stay green"
    requirement: ARCH-04
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php — 19 passed, 312 assertions"
        status: pass
    human_judgment: false
  - id: D4
    description: "Recorder emission happens only after checkpoint transactions and survives a forced publish rollback"
    requirement: ARCH-01
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTest.php#test_checkpoint_event_survives_a_forced_publish_rollback"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionInstrumentationTest.php tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php — 12 passed, 203 assertions"
        status: pass
    human_judgment: false
  - id: D5
    description: "Static and style gates green on all three extracted source files"
    requirement: ARCH-01
    verification:
      - kind: other
        ref: "./vendor/bin/phpstan analyse app/Support/Postsyncer/PublishState.php app/Actions/Postsyncer/PublishPostAction.php app/Actions/Postsyncer/PublishVideoAction.php --memory-limit=1G — 0 errors; ./vendor/bin/pint --test --dirty — passed"
        status: pass
    human_judgment: false
  - id: D6
    description: "Unmodified full-suite ./vendor/bin/pest verify — blocked by a pre-existing Windows-only laravel/pao stream_filter_remove crash in an unrelated Telegram test"
    requirement: ARCH-01
    verification: []
    human_judgment: false
    rationale: "The full suite aborts in Tests\\Unit\\Actions\\Telegram\\StartTelegramPostActionTest::test_a_photo_command_preserves_the_caption_as_an_instruction with 'stream_filter_remove(): Unable to flush filter, not removing' — the same known Windows-only failure class recorded in 02-01/02-02/02-03. Every publish-path suite was run separately and passed; no new failure was introduced."
  - id: D7
    description: "D-16 process gate — this PR must not be merged until Harun gives explicit in-chat approval"
    verification: []
    human_judgment: true
    rationale: "Chat approval is an external human decision; automation cannot establish it."

duration: 94min
completed: 2026-11-30
status: complete
---

# Phase 2 Plan 04: Publish State Extraction Summary

**One path-aware `PublishState` now owns both publish paths' guard, lease/run-token fencing, locked progress checkpoints and staged fail-closed hash check, with recorder emission kept outside transactions**

## Performance

- **Duration:** 94 min
- **Started:** 2026-11-30T09:48:00Z
- **Completed:** 2026-11-30T16:22:00Z
- **Tasks:** 3 of 3
- **Files created:** 2
- **Files modified:** 2

## Accomplishments

- `PublishState.php` (~740 lines) is a concrete final class under `app/Support/Postsyncer/`, absent from `AppServiceProvider`. It owns `alreadySucceeded`, `hasExistingPublicGroup`, `hasRunToken`/`runTokenMatches` (hash_equals), `saveProgressForRun` (locked RMW with post-only lease checks), `assertProgressShape`, `assertPlanUnchanged` (staged fail-closed home), `prepareProgress`, `recordFailureForRun`, `recordCheckpointEvent` (after transactions) and the pure helpers both orchestrators share.
- `PublishPostAction` and `PublishVideoAction` build `PublishState` in `handle()` from the publishable's workspace and delegate their guard, checkpoints, checkpoint events, progress preparation, failure recording and hash comparisons to it. `startRun()` stays video-specific; no lease column is ever written on the video path.
- Every `$progress['plan_hash']` fail-closed comparison now routes through `PublishState::planHashMatches`/`planHashesMatch`/`planGroupsMatch` or the staged `assertPlanUnchanged`/`reconcileStoredPlan`; the verbatim post- and video-specific messages are preserved. `planMetadata`/`canonicalJson`/`groupKey`/`normalizeOptions` remain byte-identical with the planners for Plan 05.
- `PublishStateTest.php` (10 tests) covers duplicate guard, exact-string token matching, post lease fencing, checkpoint persistence, the staged fail-closed message for both nouns, a forced-rollback emission proof, and video no-lease/correlation assertions.
- Golden (13), invariants (6), both publish Action suites (56 + 36), both instrumentation suites (6 + 6), the interface-fake suite (2) and the provider-contract suite (5) all pass unchanged. PHPStan level 7 reports 0 errors; Pint passes.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end shared-state slice — one post checkpoint through PublishState** — `a0617c4` (feat)
2. **Task 2: Wire the video path to the same PublishState without a lease step** — `8bedfa1` (feat)
3. **Task 3: Complete checkpoint migration and lock the extraction PR green** — `3135679` (refactor)

**Plan metadata commit:** recorded after this SUMMARY file is committed.

## Files Created/Modified

- `app/Support/Postsyncer/PublishState.php` — path-aware shared publish-state collaborator (created)
- `tests/Unit/Support/Postsyncer/PublishStateTest.php` — post + video shape suite (created)
- `app/Actions/Postsyncer/PublishPostAction.php` — delegates guard/checkpoints/state helpers to PublishState (modified)
- `app/Actions/Postsyncer/PublishVideoAction.php` — same shared collaborator, no lease step (modified)

## Decisions Made

- Config, workspace and recorder are constructor-injected per D-04; the guard state is built before `claimPost`/`startRun` and rebuilt afterward so hashing/tenancy follow the claimed publishable.
- Pure logic has one home in `PublishState` (static methods); the Actions keep only one-line private forwarders so operator `reconcile*`/`recover*` entry points need no signature churn. This is a deliberate bound on the blast radius of a behavior-preserving extraction.
- The fail-closed comparison is staged in `PublishState` at this PR only. Plan 05 will create `PlanReconciler` as the single final owner and relocate these comparisons out — there is exactly one home now and there will be exactly one then.
- `LegacyPublishProgress::isMissingAccountFailure` is reused; no legacy repair routine was reimplemented.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] PHP void-arrow-fn fatal on the post failure callback**
- **Found during:** Task 3 (syntax check after wiring `recordFailureForRun` through PublishState)
- **Issue:** `fn (Post $locked, string $error, array $opts): void => $this->updateTelegramPostRequests(...)` produced `PHP Fatal error: A void method must not return a value`, because an arrow function always returns its expression.
- **Fix:** Converted it to a regular `function (...): void { ... }` closure that calls `updateTelegramPostRequests` as a statement.
- **Files modified:** `app/Actions/Postsyncer/PublishPostAction.php`
- **Verification:** `php -l` clean; PHPStan 0 errors; post suite 56/56 and golden/invariant 19/19 green.
- **Committed in:** `3135679`

**2. [Rule 3 - Blocking] PHPStan contravariance on the current-plan factory**
- **Found during:** Task 3 (first PHPStan run)
- **Issue:** `PublishState::assertPlanUnchanged` declared `callable(Post|Video)`, but each Action's closure narrows the parameter to its own model (`Post` or `Video`) to call its typed planner. PHPStan rejected the narrower closure.
- **Fix:** The factory is now a zero-argument closure capturing the subject; `PublishState` refreshes that same object in place before invoking it, so plan recomputation still sees fresh state. The declared shape also includes `options`, matching `planMetadata`'s exact return.
- **Files modified:** `PublishState.php`, `PublishPostAction.php`, `PublishVideoAction.php`, `PublishStateTest.php`
- **Verification:** PHPStan 0 errors; golden plan-drift and both named invariants green.
- **Committed in:** `3135679`

**3. [Rule 1 - Style] Pint formatting after bulk delegate edits**
- **Found during:** Task 3 (`pint --test --dirty`)
- **Issue:** Multi-line arrow functions and empty-body braces from the bulk method-body replacements violated the Laravel Pint preset; an unused `Str`/`LegacyPublishProgress` import remained in the video Action.
- **Fix:** Ran Pint on the two Actions; re-ran the style and static gates.
- **Files modified:** `app/Actions/Postsyncer/PublishPostAction.php`, `app/Actions/Postsyncer/PublishVideoAction.php`
- **Verification:** `pint --test --dirty` passed; PHPStan 0 errors; all publish-path suites green after formatting.
- **Committed in:** `3135679`

### Scope Note

The plan's acceptance wording says duplicated helpers should be "absent from both Actions". Their **logic** is absent and single-homed in `PublishState`; one-line private forwarding methods remain so ~74 call sites across operator reconciliation paths keep their existing signatures. This keeps the extraction behavior-preserving and reviewable while still making "one fix lands once" literally true. No hash comparison remains in either Action.

---

**Total deviations:** 3 auto-fixed (1 Rule 1 fatal, 1 Rule 3 static-analysis contract, 1 Rule 1 style) plus one documented scope note. No behavior change and no new package.

## Issues Encountered

- The unmodified `./vendor/bin/pest` full-suite verify aborts in `Tests\Unit\Actions\Telegram\StartTelegramPostActionTest::test_a_photo_command_preserves_the_caption_as_an_instruction` with `stream_filter_remove(): Unable to flush filter, not removing` — the known pre-existing Windows-only `laravel/pao` cleanup failure recorded in 02-01/02-02/02-03. Every publish-path suite was run separately and passed; no publish-path test failed.
- PHP startup continues to warn about a missing `pdo_firebird` extension and SNMP MIBs on every invocation — pre-existing environment noise; no action taken.
- The PostgreSQL test container `gsd-testing-pg` was reachable throughout; Pest was run serially to avoid the shared-DB migration races recorded in 02-03.

## Known Stubs

None. `PublishState` is fully wired into both publish paths; every method has real call sites and both test shapes assert persisted DB state and emitted events.

## Threat Flags

None. This plan relocates existing guard/checkpoint/hash logic behind a concrete collaborator and adds tests. No new network endpoint, auth path, file access pattern or schema change was introduced. Threat register dispositions T-2-05 (path-aware guard), T-2-06 (post-transaction emission) and T-2-07 (single staged hash home) are all satisfied; no new threat surface beyond the plan's register.

## User Setup Required

None — no external service configuration, credentials or packages were introduced.

## Next Phase Readiness

- Plan 05 can create `PlanReconciler` as the single final owner of the fail-closed hash check and relocate the staged comparisons out of `PublishState`, then extract media resolution, with a green permanent golden baseline behind it.
- Blocker/process gate: per D-16 and CLAUDE.md, this publish-path PR must wait for Harun's explicit in-chat go before merge; one approval does not cover earlier PRs. Plan 05 must not start until the suites are green and that go is recorded (D-14).

## Self-Check: PASSED

- `app/Support/Postsyncer/PublishState.php` and `tests/Unit/Support/Postsyncer/PublishStateTest.php` exist on disk; both modified Actions exist.
- All three task commits (`a0617c4`, `8bedfa1`, `3135679`) are ancestors of HEAD; measured delta is 3 commits from `4040313` to `3135679`.
- No stub/TODO/FIXME patterns in any created or modified file.
- Pre-existing working-tree changes (`.planning/config.json`, `.planning/state.json`, `composer.json`, `composer.lock`, untracked `.planning/phases/.../02-PATTERNS.md`, `.planning/ui-reviews/`, `.playwright-mcp/`) were left untouched and unstaged.
- STATE.md / ROADMAP.md / REQUIREMENTS.md were not modified by this plan (orchestrator-owned artifacts).

---
*Phase: 02-publish-path-decomposition*
*Completed: 2026-11-30*
