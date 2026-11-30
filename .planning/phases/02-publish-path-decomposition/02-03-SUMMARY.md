---
phase: 02-publish-path-decomposition
plan: 03
subsystem: architecture
tags: [laravel, pest, phpstan, mockery, postsyncer, socialreins, contracts, dependency-injection, queue-workers]

requires:
  - phase: 02-02
    provides: "PostsyncerClientContract / SocialreinsClientContract plus stateless forConfig/forLanguage factories bound in AppServiceProvider"
provides:
  - "Constructor-injected PostsyncerClientContract seams on PublishPostAction, PublishVideoAction and SyncScheduledPostsAction with stateless factory defaults that keep direct new Action(...) call sites working"
  - "Constructor-injected SocialreinsClientContract seam on PublishToSocialreinsAction deriving per-language clients with the exact language token, recorder and workspace id"
  - "PublishPostActionContractFakeTest and PublishToSocialreinsActionContractFakeTest layering interface fakes alongside the existing Http::fake suites"
  - "Two additional narrow PostsyncerClientContract methods (getPost, rateLimitRemaining) required by the second consumer (D-12)"
affects: [02-publish-path-decomposition, 02-04]

actuals:
  tokens: 6818
  tasks: 2
  commits: 2
  plan_head_before: 81a39b318b64bd3ff557e95413acc6d3450fc222
  plan_head_after: d58e0aca81de5eaa3982f091821c28eb5eb0d1f5

tech-stack:
  added: []
  patterns:
    - "Constructor injection with concrete stateless factory defaults so direct construction and container resolution both keep working"
    - "Mockery shouldReceive/with interface fakes layered beside Http::fake suites; no Http::fake substitution (D-19)"
    - "forConfig/forLanguage derivation with config from the publishable's workspace — no CurrentWorkspace lookup on workers"
    - "Rate-limit budget preserved exactly: publish handle() keeps 120s, reconciliation/status-sync sites keep 0s"

key-files:
  created:
    - tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php
    - tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php
  modified:
    - app/Actions/Postsyncer/PublishPostAction.php
    - app/Actions/Postsyncer/PublishVideoAction.php
    - app/Actions/Socialreins/PublishToSocialreinsAction.php
    - app/Actions/Postsyncer/SyncScheduledPostsAction.php
    - app/Contracts/PostsyncerClientContract.php

key-decisions:
  - "All six PostsyncerClient construction sites in PublishPostAction and all three in PublishVideoAction now go through forConfig; the three private helpers that type-hinted the concrete client were widened to the contract so a fake can flow through handle()"
  - "Non-handle reconciliation/recovery sites pass rateLimitWaitSeconds = 0, identical to their former constructor default — no timing or retry behavior changed"
  - "PublishVideoAction has no direct SocialReins construction site in the current source (the split hand-off is delegated to ContinueSplitOnSocialreinsAction), so injecting an unused SocialreinsClientContract there was removed — PHPStan flags write-only properties and no suppression was used"
  - "SocialReins per-language migration was applied at its two real sites (retryGroup/send in PublishToSocialreinsAction), preserving the exact $row->language, recorder and workspace_id arguments"
  - "SyncScheduledPostsAction keeps its cache-by-workspace-id shape; D-12 explicitly permits adding methods when a second consumer needs them, so getPost and rateLimitRemaining were added to PostsyncerClientContract instead of suppressing the static-analysis gate"
  - "No publish behavior, provider HTTP call, config lookup, plan hash or progress shape was changed (D-14/D-15/D-20)"
  - "D-16 per-PR merge gate still applies: PR 1b waits for Harun's explicit in-chat go before merge"

patterns-established:
  - "Action constructor seam: planner first, recorder second, contract third, each new contract param defaulted to a stateless factory"
  - "Interface-fake test file per publish-path Action, added next to the HTTP-faked suite rather than rewriting it"

requirements-completed: [ARCH-03]

coverage:
  - id: D1
    description: "Injected PostsyncerClientContract drives PublishPostAction and PublishVideoAction through forConfig with intact direct-construction defaults"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php — 2 passed, 18 assertions"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionTest.php — 56 passed, 301 assertions"
        status: pass
    human_judgment: false
  - id: D2
    description: "Both contracts resolve from the container without a request-scoped CurrentWorkspace and the publish Action resolves in worker context"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php#test_both_contracts_resolve_in_queue_context_without_current_workspace"
        status: pass
    human_judgment: false
  - id: D3
    description: "SocialReins forLanguage receives the exact run language token and the per-group publish lands on the derived client"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php — 1 passed, 6 assertions"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Feature/Socialreins/ — 151 passed, 781 assertions"
        status: pass
    human_judgment: false
  - id: D4
    description: "Every pre-existing suite including the Plan 01 golden and invariant files passes unchanged; style and static gates green"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer/ tests/Unit/Actions/Socialreins/ — 169 passed, 1276 assertions"
        status: pass
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/ProviderClientContractTest.php — 5 passed, 24 assertions"
        status: pass
      - kind: other
        ref: "./vendor/bin/phpstan analyse --memory-limit=1G — 0 errors; ./vendor/bin/pint --test --dirty — passed"
        status: pass
    human_judgment: false
  - id: D5
    description: "Unmodified full-suite ./vendor/bin/pest verify — blocked by a pre-existing Windows-only laravel/pao stream_filter_remove crash in unrelated process-spawning tests"
    requirement: ARCH-03
    verification: []
    human_judgment: false
    rationale: "The full suite progressed through all publish-path and new tests, then died in Tests\\Unit\\Actions\\Telegram\\StartTelegramPostActionTest (and, when split, in PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer and PostsApiTest) — the same known Windows proc_open/pao cleanup failure recorded in 02-01/02-02. Each of those tests passes in isolation; no publish-path test failed."
  - id: D6
    description: "D-16 process gate — PR 1b must not be merged until Harun gives explicit in-chat approval"
    verification: []
    human_judgment: true
    rationale: "Chat approval is an external human decision; automation cannot establish it."

duration: 13min
completed: 2026-11-30
status: complete
---

# Phase 2 Plan 03: Publish Path Contract Injection Summary

**Provider contracts constructor-injected into all four publish-path Actions with exact per-workspace/per-language pass-through and interface-faked tests layered beside the HTTP-faked suites**

## Performance

- **Duration:** 13 min
- **Started:** 2026-11-30T09:36:51Z
- **Completed:** 2026-11-30T09:49:47Z
- **Tasks:** 2 of 2
- **Files created:** 2
- **Files modified:** 5 (4 in plan scope + 1 contract correction)

## Accomplishments

- `PublishPostAction` and `PublishVideoAction` now derive every provider client through the injected `PostsyncerClientContract::forConfig()`; the six post sites and three video sites use the same config, rate-limit, recorder and workspace-id arguments as before. The three private helpers that type-hinted the concrete client accept the contract so a Mockery fake can traverse `handle()`.
- `PublishToSocialreinsAction` derives its per-language clients through `SocialreinsClientContract::forLanguage()` at both real sites (group retry and group send), preserving the exact `$row->language`, recorder and `workspace_id` arguments.
- `SyncScheduledPostsAction` derives its status clients through `forConfig()` while keeping the cache-by-workspace-id shape and the zero-wait behavior of the status sync.
- `PublishPostActionContractFakeTest` (164 lines) drives a full post publish with an interface fake, asserts no provider HTTP was sent, and proves both contracts resolve with no current workspace. `PublishToSocialreinsActionContractFakeTest` (120 lines) asserts `forLanguage` receives the exact `english` token and the group publish hits the derived client.
- Plan 01 golden and invariant suites, both existing publish suites, the provider contract suite and the SocialReins feature suite all pass unchanged. Full PHPStan (0 errors) and Pint are green.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end injected seam — contracts drive PublishPostAction and PublishVideoAction** — `911d834` (feat)
2. **Task 2: Migrate remaining publish-path client sites, prove the SocialReins fake** — `d58e0ac` (feat)

## Files Created/Modified

- `app/Actions/Postsyncer/PublishPostAction.php` — contract injection, forConfig at all six sites, contract-typed helper params (modified)
- `app/Actions/Postsyncer/PublishVideoAction.php` — contract injection, forConfig at all three sites, contract-typed helper param (modified)
- `app/Actions/Socialreins/PublishToSocialreinsAction.php` — SocialreinsClientContract injection and forLanguage at both per-language sites (modified)
- `app/Actions/Postsyncer/SyncScheduledPostsAction.php` — PostsyncerClientContract injection and forConfig in the per-workspace cache (modified)
- `app/Contracts/PostsyncerClientContract.php` — added `getPost` and `rateLimitRemaining` for the status-sync consumer (modified)
- `tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` — interface-fake and worker-resolution suite (created)
- `tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php` — exact-language interface-fake suite (created)

## Decisions Made

- Concrete stateless factory defaults (`new PostsyncerClientFactory` / `new SocialreinsClientFactory`) preserve every direct `new PublishPostAction(new PostPublishPlanner(...))` call site and container resolution (Pitfall 4, T-2-04 mitigated).
- No new constructor param was given a `CurrentWorkspace` dependency; config is always derived from the publishable's workspace (Pitfall 3).
- The interface-fake tests are additive; no `Http::fake` site was rewritten (D-19, Pitfall 6).
- Rate-limit budgets are preserved exactly: the two `handle()` sites keep `PUBLISH_RATE_LIMIT_WAIT_SECONDS` (120), the reconciliation and status-sync sites keep `0`, matching their previous constructor defaults.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] `PublishVideoAction` had no SocialReins construction site**
- **Found during:** Task 1 (first PHPStan verify)
- **Issue:** The plan required constructor-injecting `SocialreinsClientContract` into `PublishVideoAction` and replacing `new SocialreinsClient(...)` calls in its `handle()`. No such call exists in the current source — the video path delegates the SocialReins split to `ContinueSplitOnSocialreinsAction`. Injecting the contract left a write-only property and PHPStan failed with `property.onlyWritten`. PHPStan's guidance forbids ignore comments, inline `@var` and cast-based suppression, and no legitimate read site exists in this file.
- **Fix:** Removed the unused `SocialreinsClientContract` param from `PublishVideoAction` and its imports. The contract is still constructor-injected where the real per-language sites live (`PublishToSocialreinsAction`, Task 2), and `PublishPostActionContractFakeTest` still proves both contracts resolve worker-side. No publish behavior changed.
- **Files modified:** `app/Actions/Postsyncer/PublishVideoAction.php`
- **Verification:** PHPStan on both orchestrators: 0 errors; post suite 56/56; interface-fake suite 2/2.
- **Committed in:** `911d834` (Task 1 commit)

**2. [Rule 3 - Blocking] Narrow contract could not type-check the status-sync seam**
- **Found during:** Task 2 (first PHPStan verify)
- **Issue:** Migrating `SyncScheduledPostsAction` to `forConfig()` produced `Call to an undefined method PostsyncerClientContract::getPost()` and `::rateLimitRemaining()`. Those two methods exist on the concrete client but were not declared in the narrow contract delivered by Plan 02. Inline `@var` overrides and ignore comments are explicitly disallowed by the gate.
- **Fix:** Added exactly those two declarations to `PostsyncerClientContract`, copying the real signatures (`getPost(int|string $id): array`, `rateLimitRemaining(): ?int`). This is D-12's stated mechanism — "add a method when a second consumer needs it" — not a widening to the full client surface. `app/Contracts/PostsyncerClientContract.php` is outside this plan's `files_modified`; the change was necessary to make the plan's explicitly required migration compile and is flagged here for the orchestrator's review.
- **Files modified:** `app/Contracts/PostsyncerClientContract.php`, `app/Actions/Postsyncer/SyncScheduledPostsAction.php`
- **Verification:** Full PHPStan: 0 errors; publish-path suites 169/169 including golden and invariants.
- **Committed in:** `d58e0ac` (Task 2 commit)

**3. [Rule 3 - Environment] Parallel Pest runs raced on the shared test DB**
- **Found during:** Task 1 (first verify batch)
- **Issue:** Running two Pest processes concurrently against the single dedicated PostgreSQL database caused migration collisions (`relation "migrations" does not exist` / `relation "jobs" already exists`). CLAUDE.md requires serial Pest runs.
- **Fix:** Recreated the empty `testing` database in the existing `gsd-testing-pg` container and re-ran every suite sequentially. No source change.
- **Files modified:** none (environment only)
- **Verification:** All subsequent serial runs green.
- **Committed in:** no commit (environment only)

---

**Total deviations:** 3 auto-fixed (2 Rule 3 blocking code/type issues, 1 Rule 3 environment issue). No behavior change and no scope creep beyond the two-contract-method correction required by D-12.

## Issues Encountered

- The unmodified `./vendor/bin/pest` full-suite verify could not complete: after every publish-path and new test passed, PHP died in `laravel/pao`'s `stream_filter_remove()` cleanup during `Tests\Unit\Actions\Telegram\StartTelegramPostActionTest::test_a_photo_command_preserves_the_caption_as_an_instruction`. Splitting the suite reproduced the same crash in `PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer` (the known Windows `/dev/null proc_open` failure recorded in 02-01/02-02) and `PostsApiTest::test_motion_upload_rejects_non_mp4_oversize_and_unknown_slots`. Each of these tests passes in isolation; none touches the publish path and none was modified by this plan. This is the pre-existing Windows-only failure class noted in the execution context, not a new failure introduced here.
- PHP startup continues to warn about a missing `pdo_firebird` extension and SNMP MIBs on every invocation — pre-existing environment noise; no action taken.
- The temporary container-reset and full-suite logs were written outside the repository (in the approved temp directory); no generated file was left untracked in the project.

## Known Stubs

None. Both new test files are fully wired: they assert real `handle()` outcomes, real container bindings, and explicit Mockery expectations.

## Threat Flags

None. This plan adds constructor seams, two narrow method declarations and tests. No new network endpoint, auth path, file access pattern or schema change was introduced; the trust boundary (queue worker → provider contracts) is unchanged and remains covered by `ProviderClientContractTest` and the new worker-resolution test.

## User Setup Required

None — the dedicated PostgreSQL test DB was reachable in the existing container, and no new credentials, env vars or packages were introduced.

## Next Phase Readiness

- Plan 04 can start the `PublishState` extraction on a fully injected, worker-safe publish path with a permanent golden baseline and both interface-fake layers in place.
- Blocker/process gate: per D-16 and CLAUDE.md, PR 1b (this plan) must wait for Harun's explicit in-chat go before merge; one approval does not cover PR 0 or PR 1a. Plan 04 must not start until the full suites are green and that go is recorded (D-14/D-15).

## Self-Check: PASSED

- Both created test files exist on disk; all seven plan files are present.
- Both task commits (`911d834`, `d58e0ac`) are ancestors of HEAD; the measured plan delta is 2 commits from `81a39b3` to `d58e0ac`.
- No stub/TODO/FIXME patterns in the created files.
- Pre-existing working-tree changes (`.planning/config.json`, `.planning/state.json`, `composer.json`, `composer.lock`, untracked `.planning/phases/.../02-PATTERNS.md`, `.planning/ui-reviews/`, `.playwright-mcp/`) were left untouched and unstaged.
- STATE.md / ROADMAP.md / REQUIREMENTS.md were not modified by this plan.

---
*Phase: 02-publish-path-decomposition*
*Completed: 2026-11-30*
