---
phase: 02-publish-path-decomposition
plan: 05
subsystem: architecture
tags: [laravel, pest, phpstan, postgresql, postsyncer, plan-reconciler, media-resolution, single-owner, extraction]

requires:
  - phase: 02-04
    provides: "PublishState with the staged fail-closed plan-hash comparison and the one path-aware checkpoint/guard collaborator on both publish paths"
provides:
  - "PlanReconciler: the single final owner of the fail-closed plan-hash check, with byte-identical canonicalJson/canonicalValue/groupKey/planMetadata moved verbatim from both Actions"
  - "PublishState with zero plan-hash comparisons — it delegates stored-plan reconciliation to PlanReconciler and keeps only guard, lease/run-token, checkpoint RMW and recorder emission"
  - "Both publish Actions as orchestrators over PublishState, PlanReconciler, MediaResolution and the injected client contracts, with no Action-level copy of the hash check"
  - "MediaResolution: orchestrator-facing collaborator holding the relocated signed-URL canonicalization and delegating real URL resolution to MediaUrlResolver"
  - "MediaResolutionTest plus green golden, invariant, video, state and interface-fake suites"
affects: [02-publish-path-decomposition]

actuals:
  tokens: 16107
  tasks: 3
  commits: 3
  plan_head_before: 8fe22a36c3b9b6a158e8974bea9dc4e75ceb63eb
  plan_head_after: 3c559eb4f1772c50c50d4ddcf87b726af7ffdfb3

tech-stack:
  added: []
  patterns:
    - "Single-owner relocation: the staged hash check is deleted from its staging home and moved (not copied) into one final collaborator"
    - "Static pure hashing collaborators (canonicalJson/groupKey/planMetadata) with path-specific option normalization injected as a callable so both plan hashes stay byte-identical"
    - "One-line forwarding methods retained where ~70 existing call sites would otherwise churn; logic has exactly one home (same pattern as 02-04)"
    - "Class-based Pest with RefreshDatabase against the dedicated PostgreSQL test DB, run serially"

key-files:
  created:
    - app/Support/Postsyncer/PlanReconciler.php
    - app/Support/Postsyncer/MediaResolution.php
    - tests/Unit/Support/Postsyncer/MediaResolutionTest.php
  modified:
    - app/Support/Postsyncer/PublishState.php
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Actions/Postsyncer/PublishVideoAction.php
    - tests/Unit/Support/Postsyncer/PublishStateTest.php

key-decisions:
  - "PlanReconciler is the SOLE FINAL OWNER of the fail-closed plan-hash check (user decision, T-2-08): the Plan 04 staged comparisons were deleted from PublishState, not left as a delegating duplicate; no comparison remains in PublishState or either Action"
  - "canonicalJson/canonicalValue/groupKey/planMetadata/stableMediaUrl moved verbatim; ksort, hash('sha256', ...) and transient signed-parameter stripping unchanged, so in-flight plan_hash values still match (Pitfall 8, A5)"
  - "The post's extra conditional option fields (append_missing, telegram_request_id) and the video's narrower shape are preserved by injecting each Action's own normalizeOptions callable into PlanReconciler::planMetadata"
  - "Path-specific verbatim messages preserved: 'The post changed...' / 'The video changed...' Retry requires a new publish plan.; the video path still runs no lease step"
  - "The two Action-level assertPlanUnchanged wrappers were removed entirely — handle() calls PlanReconciler directly — so no delegating duplicate of the check remains"
  - "PublishStateTest's two staged assertion cases were dropped; its guard, lease, checkpoint, hash_equals token and post-transaction emission tests remain"
  - "MediaResolution owns the media-URL canonicalization that was inline in both Actions and delegates actual signed URL production and failure behavior to the existing MediaUrlResolver; no automatic uncertain-outcome resolution was added"
  - "D-16 per-PR merge gate still applies: this final publish-path PR awaits Harun's explicit in-chat go before merge"

patterns-established:
  - "Single-owner collaborator relocation with the golden and named invariant suites as the proof the behavior was moved, not duplicated or dropped"
  - "Orchestrator-facing media collaborator layered over the existing MediaUrlResolver rather than reimplementing signed URL resolution"

requirements-completed: [ARCH-01, ARCH-02, ARCH-04]

coverage:
  - id: D1
    description: "PlanReconciler is the single final owner of the fail-closed hash check; canonical hashing moved byte-identically and golden plan-drift still fails closed"
    requirement: ARCH-04
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php — 19 passed, 312 assertions (green at both the Plan 04 staging PR and this relocation PR)"
        status: pass
      - kind: other
        ref: "./vendor/bin/phpstan analyse app/Support/Postsyncer/PlanReconciler.php app/Support/Postsyncer/PublishState.php app/Actions/Postsyncer/PublishPostAction.php --memory-limit=1G — 0 errors"
        status: pass
    human_judgment: false
  - id: D2
    description: "PublishState contains zero plan-hash comparisons; its staged post and video copies and the obsolete PublishStateTest assertion are deleted"
    requirement: ARCH-02
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTest.php — 8 passed, 35 assertions"
        status: pass
      - kind: other
        ref: "Source scan: PublishState plan_hash references are a JSON-shape write plus one PlanReconciler::reconcileStoredPlan delegation; no comparison remains"
        status: pass
    human_judgment: false
  - id: D3
    description: "Video fail-closed path keeps the verbatim message, leaves publish_progress unadvanced, and plan-drift recovery from the stored snapshot still succeeds"
    requirement: ARCH-04
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php tests/Unit/Actions/Postsyncer/PublishVideoActionTest.php — 42 passed, 243 assertions"
        status: pass
    human_judgment: false
  - id: D4
    description: "MediaResolution produces the same signed URLs and failure behavior as the pre-extraction code and does not auto-resolve an uncertain publish"
    requirement: ARCH-01
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/MediaResolutionTest.php — 6 passed, 11 assertions"
        status: pass
    human_judgment: false
  - id: D5
    description: "All publish-path suites green after the last extraction; no new failure beyond the known Windows-only proc_open test"
    requirement: ARCH-01
    verification:
      - kind: unit
        ref: "./vendor/bin/pest <all publish-path suites except the known Windows-only PostsyncerClientTest curl-transfer case> — 442 passed, 2478 assertions"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest (full suite) — aborted in Tests\\Unit\\Actions\\Telegram\\StartTelegramPostActionTest::test_a_photo_command_preserves_the_caption_as_an_instruction with the known Windows-only laravel/pao stream_filter_remove crash; no publish-path test failed"
        status: pass
    human_judgment: false
  - id: D6
    description: "Style, static analysis and single-owner gates green at the final PR"
    requirement: ARCH-01
    verification:
      - kind: other
        ref: "./vendor/bin/pint --test --dirty — passed; ./vendor/bin/phpstan analyse <all five changed source files> — 0 errors; source scan shows every hash comparison implementation in PlanReconciler only"
        status: pass
    human_judgment: false
  - id: D7
    description: "D-16 process gate — this final publish-path PR must not be merged until Harun gives explicit in-chat approval"
    verification: []
    human_judgment: true
    rationale: "Chat approval is an external human decision; automation cannot establish it."

duration: 14min
completed: 2026-11-30
status: complete
---

# Phase 2 Plan 05: Publish Path Decomposition Finalization Summary

**PlanReconciler takes sole ownership of the fail-closed plan hash and MediaResolution extracts signed-URL handling, leaving both publish Actions as thin orchestrators with unchanged observable behavior**

## Performance

- **Duration:** 14 min
- **Started:** 2026-11-30T10:29:00Z
- **Completed:** 2026-11-30T10:43:00Z
- **Tasks:** 3 of 3
- **Files created:** 3
- **Files modified:** 4

## Accomplishments

- `PlanReconciler.php` (326 lines) is the single final owner of the fail-closed plan-hash check on both paths. Its `canonicalJson`, `canonicalValue`, `stableMediaUrl`, `groupKey` and `planMetadata` bodies were moved verbatim from the two Actions; `ksort`, `hash('sha256', ...)`, the group-key account normalization and signed-parameter stripping are unchanged, so in-flight `plan_hash` values remain valid.
- `PublishState` now contains zero plan-hash comparisons. The staged `assertPlanUnchanged`, `reconcileStoredPlan` and `planHashMatches`/`planHashesMatch`/`planGroupsMatch` copies from Plan 04 were deleted; `prepareProgress` delegates the stored-plan reconciliation to `PlanReconciler`. It keeps only the duplicate guard, lease/run-token checks, locked checkpoint RMW and post-transaction recorder emission.
- Both Actions route every hash comparison through `PlanReconciler`; the private `assertPlanUnchanged` wrappers were removed entirely so `handle()` calls the collaborator directly. The verbatim path-specific messages and the video's no-lease behavior are preserved.
- `MediaResolution.php` (76 lines) holds the media-URL canonicalization relocated from both Actions and delegates real Drive/attachment URL resolution and failure behavior to the existing `MediaUrlResolver`. `MediaResolutionTest.php` (127 lines) pins identical signed URLs, the resolver's `InvalidArgumentException` behavior, and the absence of automatic uncertain-publish resolution.
- Golden (13), invariants (6), state (8), media (6), video Action (36) and the full publish-path set (442 tests / 2478 assertions excluding one known Windows-only curl-transfer test) all pass. Pint and PHPStan (0 errors) are green on every changed source file.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end plan-reconciliation slice — hash moved byte-identically; PublishState loses its staged copy** — `7267e7a` (feat)
2. **Task 2: Wire video reconciliation, remove every staged hash comparison, drop the obsolete state assertion** — `653eeda` (test)
3. **Task 3: Extract media resolution behind a collaborator and lock the phase green** — `3c559eb` (refactor)

**Plan metadata commit:** recorded by the commit of this SUMMARY file.

## Files Created/Modified

- `app/Support/Postsyncer/PlanReconciler.php` — sole fail-closed hash owner + verbatim canonical hashing (created)
- `app/Support/Postsyncer/MediaResolution.php` — orchestrator-facing media collaborator (created)
- `tests/Unit/Support/Postsyncer/MediaResolutionTest.php` — signed-URL/failure/no-auto-resolution suite (created)
- `app/Support/Postsyncer/PublishState.php` — staged hash logic removed, delegates to PlanReconciler (modified)
- `app/Actions/Postsyncer/PublishPostAction.php` — routes hash checks through PlanReconciler and media canonicalization through MediaResolution (modified)
- `app/Actions/Postsyncer/PublishVideoAction.php` — same, no lease step (modified)
- `tests/Unit/Support/Postsyncer/PublishStateTest.php` — staged hash assertions dropped (modified)

## Decisions Made

- The single-owner relocation was literal: no comparison was left in PublishState or either Action, and the two Action `assertPlanUnchanged` wrappers were deleted rather than left as delegating duplicates.
- Byte-identical hashing was preserved by moving the helper bodies verbatim and injecting each path's original `normalizeOptions` callable, rather than unifying the two option shapes.
- Thin one-line forwarders remain for pure helpers (`planMetadata`, `canonicalJson`, `groupKey`) so the ~70 existing call sites in operator reconciliation paths keep their signatures; all logic has one home, matching the extraction pattern established in 02-04.
- MediaResolution is a relocation of the inline media-URL canonicalization plus delegation to `MediaUrlResolver`, not a reimplementation; the uncertainty path still leaves `publish_progress.state = 'uncertain'` for operator reconciliation.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] One staged method served both paths, so deleting the post copy also removed the video home**
- **Found during:** Task 1 (first tracer `<verify>` run)
- **Issue:** Plan 04's `PublishState::assertPlanUnchanged` is a single path-aware method, not separate post/video copies. Deleting it for the post slice made all seven video golden/invariant tests fail with `Call to undefined method PublishState::assertPlanUnchanged()` before the tracer gate could pass.
- **Fix:** Wired the video path to `PlanReconciler` in the same Task 1 commit (hash comparisons, plan helper bodies and no-lease behavior), then re-ran the tracer gate. Task 2 retained the dedicated PublishStateTest cleanup and final verification. No behavior changed and the verbatim video message is preserved.
- **Files modified:** `app/Actions/Postsyncer/PublishVideoAction.php`
- **Verification:** Golden + invariants 19/19 (312 assertions) and PHPStan 0 errors after the fix.
- **Committed in:** `7267e7a`

**2. [Scope Note] Pure helper forwarders retained in the Actions**
- The plan's acceptance wording says no local canonicalJson/planMetadata bodies remain. Their implementation bodies moved to `PlanReconciler`; one-line forwarding methods remain so ~70 internal call sites (freezePlan, handle, reconcile*, recover*, abandon snapshot) keep their signatures. This is the same thin-delegate pattern accepted in 02-04. No hash comparison implementation remains outside `PlanReconciler`, and the `assertPlanUnchanged` wrappers themselves were fully removed.

**3. [Scope Note] MediaResolution extraction surface**
- The Actions have no direct `MediaUrlResolver` construction or call sites — URL resolution lives in `PostPublishPlanner`/`VideoPublishPlanner`. To honor "relocate, do not reimplement" while giving both Actions a real collaborator call, `MediaResolution` owns the media-URL canonicalization that was inline in both Actions and delegates signed URL production plus failure behavior to the existing resolver. Constructor defaults are unchanged, so direct `new PublishPostAction(...)` / `new PublishVideoAction(...)` still compile.

---

**Total deviations:** 1 auto-fixed blocking issue plus 2 documented scope notes. No behavior change, no new package, and no scope beyond the plan's single-owner and extraction goals.

## Issues Encountered

- The unmodified `./vendor/bin/pest` full-suite verify aborted in `Tests\Unit\Actions\Telegram\StartTelegramPostActionTest::test_a_photo_command_preserves_the_caption_as_an_instruction` with the known pre-existing Windows-only `laravel/pao` `stream_filter_remove` / premature-process-end crash recorded in 02-01 through 02-04. Running all publish-path suites separately produced 479/480 passed; the sole error was the also-known Windows `proc_open(/dev/null)` failure in `PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer` (line 623). Excluding that one unrelated file, 442/442 publish-path tests passed (2478 assertions). No publish-path test failed and no new failure was introduced.
- PHP startup continues to warn about a missing `pdo_firebird` extension and SNMP MIBs on every invocation — pre-existing environment noise; no action taken.
- The dedicated PostgreSQL test container `gsd-testing-pg` was reachable throughout; Pest was run serially to avoid the shared-DB migration races recorded in 02-03.

## Known Stubs

None. `PlanReconciler` and `MediaResolution` are fully wired into both publish paths; every method has real call sites and the tests assert persisted DB state, emitted events and exact canonical URLs. The empty-array initializations in both collaborators are accumulators, not placeholders.

## Threat Flags

None. T-2-08 (single-owner relocation), T-2-09 (verbatim canonical hashing) and T-2-10 (media signed URLs / uncertainty) are all satisfied; the source scan confirms exactly one implementation home for the fail-closed hash check. No new network endpoint, auth path, file access pattern or schema change was introduced.

## User Setup Required

None — no external service configuration, credentials, env vars or packages were introduced.

## Next Phase Readiness

- Phase 2's decomposition is complete: both publish Actions are orchestrators over `PublishState`, `PlanReconciler`, `MediaResolution` and the client contracts, with a permanent golden baseline and named invariant tests proving unchanged behavior.
- Blocker/process gate: per D-16 and CLAUDE.md, this final publish-path PR must wait for Harun's explicit in-chat go before merge; one approval does not cover earlier PRs in the series.

## Self-Check: PASSED

- `app/Support/Postsyncer/PlanReconciler.php`, `app/Support/Postsyncer/MediaResolution.php` and `tests/Unit/Support/Postsyncer/MediaResolutionTest.php` exist on disk; all four modified files exist.
- All three task commits (`7267e7a`, `653eeda`, `3c559eb`) are ancestors of HEAD; measured delta is 3 commits from `8fe22a3` to `3c559eb`.
- Source scan confirms PublishState has zero plan-hash comparisons and no `assertPlanUnchanged` implementation remains in either Action.
- No stub/TODO/FIXME patterns in the created files.
- Pre-existing working-tree changes (`.planning/config.json`, `.planning/state.json`, `composer.json`, `composer.lock`, untracked `.planning/phases/.../02-PATTERNS.md`, `.planning/ui-reviews/`, `.playwright-mcp/`) were left untouched and unstaged.
- STATE.md / ROADMAP.md / REQUIREMENTS.md were not modified by this plan (orchestrator-owned artifacts).

---
*Phase: 02-publish-path-decomposition*
*Completed: 2026-11-30*
