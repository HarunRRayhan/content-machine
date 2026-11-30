---
phase: 02-publish-path-decomposition
plan: 02
subsystem: architecture
tags: [laravel, pest, phpstan, postsyncer, socialreins, contracts, dependency-injection, queue-workers]

requires:
  - phase: 02-01
    provides: "Permanent golden + invariant baseline proving publish behavior is unchanged by this contracts PR"
provides:
  - "PostsyncerClientContract and SocialreinsClientContract in app/Contracts: narrow publish call-site surfaces plus forConfig/forLanguage factory seams"
  - "PostsyncerClient and SocialreinsClient implement the contracts; factory methods return contract-typed clients carrying the exact config/language, recorder and workspace id"
  - "Stateless PostsyncerClientFactory / SocialreinsClientFactory bound in AppServiceProvider with no CurrentWorkspace lookup"
  - "ProviderClientContractTest proving instance-of, exact pass-through, and container resolution with no request-scoped workspace"
affects: [02-publish-path-decomposition, 02-03]

actuals:
  tokens: 13732
  tasks: 2
  commits: 2
  plan_head_before: a1f32f06b8115f3207ccd382e25c89f17ba38fea
  plan_head_after: 2bcb01284be99402e7e6706081712b13744934a7

tech-stack:
  added: []
  patterns:
    - "Two distinct narrow app/Contracts interfaces (D-09/D-12) implemented by the concrete clients; methods limited to publish call sites"
    - "Stateless bind(Contract::class, Factory::class) wiring — no CurrentWorkspace closure, safe on queue workers"
    - "forConfig()/forLanguage() config-bearing factory methods return contract-typed clients and preserve phase 1 recorder + workspace id correlation"

key-files:
  created:
    - app/Contracts/PostsyncerClientContract.php
    - app/Contracts/SocialreinsClientContract.php
    - app/Support/Postsyncer/PostsyncerClientFactory.php
    - app/Support/Socialreins/SocialreinsClientFactory.php
    - tests/Unit/Support/Postsyncer/ProviderClientContractTest.php
  modified:
    - app/Support/Postsyncer/PostsyncerClient.php
    - app/Support/Socialreins/SocialreinsClient.php
    - app/Providers/AppServiceProvider.php

key-decisions:
  - "Two separate interfaces, not one driver-agnostic publish contract; each declares only the methods the publish Actions call today plus its factory method (D-09/D-12)"
  - "forConfig(PostsyncerConfig, int, ?PublishEventRecorder, ?int) and forLanguage(SocialreinsConfig, string, ?PublishEventRecorder, ?int) return contract-typed clients built from exactly the passed arguments (D-11, Open Question 1 resolved)"
  - "SocialReins per-language derivation keeps the exact requested token and the recorder + workspaceId pass-through; no fallback to the base client's language (Pitfall 9)"
  - "AppServiceProvider uses plain stateless bind lines and deliberately does not copy the Pexels CurrentWorkspace closure (Pitfall 3)"
  - "No app/Actions/ file was touched — seam injection into the publish Actions is Plan 03 (D-15)"
  - "Factories extend their concrete clients to satisfy the contracts' full publish method surface; their blank config exists only so the container can construct them worker-side — provider calls must go through forConfig()/forLanguage()"
  - "D-16 per-PR merge gate still applies: PR 1a waits for Harun's explicit in-chat go before merge"

patterns-established:
  - "Contract + factory seam: contracts in app/Contracts, bound to stateless factories in AppServiceProvider, injected later (Plan 03)"
  - "ProviderClientContractTest class-based Pest suite: instance-of, private-state pass-through, and worker-context container resolution"

requirements-completed: [ARCH-03]

coverage:
  - id: D1
    description: "Two narrow provider client contracts exist in app/Contracts and both concrete clients implement them with forConfig/forLanguage factory methods"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/ProviderClientContractTest.php — 5 passed, 24 assertions"
        status: pass
    human_judgment: false
  - id: D2
    description: "Per-language SocialReins client keeps the exact requested language token plus recorder and workspace id; forConfig carries the exact config/rate-limit context"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/ProviderClientContractTest.php#test_for_language_returns_a_contract_typed_client_with_the_exact_language_and_context"
        status: pass
    human_judgment: false
  - id: D3
    description: "Both contracts resolve from the container with no current workspace and derive working clients without a request singleton"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Support/Postsyncer/ProviderClientContractTest.php#test_both_client_contracts_resolve_on_a_worker_with_no_current_workspace"
        status: pass
    human_judgment: false
  - id: D4
    description: "No provider HTTP behavior changed: golden baseline, post and video publish suites stay green; full phpstan and pint gates green"
    requirement: ARCH-03
    verification:
      - kind: unit
        ref: "./vendor/bin/pest tests/Unit/Actions/Postsyncer tests/Unit/Support/Postsyncer tests/Unit/Support/Socialreins tests/Unit/Actions/Socialreins tests/Feature/Socialreins — 462/463 passed (1 known pre-existing Windows /dev/null proc_open failure)"
        status: pass
      - kind: other
        ref: "./vendor/bin/phpstan analyse --memory-limit=1G — 0 errors; ./vendor/bin/pint --test --dirty — passed"
        status: pass
    human_judgment: false
  - id: D5
    description: "D-16 process gate — this publish-path PR must not be merged until Harun gives explicit in-chat approval"
    verification: []
    human_judgment: true
    rationale: "Chat approval is an external human decision; automation cannot establish it."

duration: 27min
completed: 2026-11-30
status: complete
---

# Phase 2 Plan 02: Provider Client Contracts Summary

**Two narrow PostSyncer/SocialReins contracts with stateless worker-safe factories and forConfig/forLanguage seams, with no publish Action or provider behavior changed**

## Performance

- **Duration:** 27 min
- **Started:** 2026-11-30T15:07:00+06:00
- **Completed:** 2026-11-30T15:34:00+06:00
- **Tasks:** 2 of 2
- **Files created:** 5
- **Files modified:** 3

## Accomplishments

- `PostsyncerClientContract` and `SocialreinsClientContract` introduce the D-09/D-12 seams in `app/Contracts`: five publish-called PostSyncer methods + `forConfig`, and `createGroup`/`retryGroup` + `forLanguage`. No full client surface was mirrored.
- `PostsyncerClient` and `SocialreinsClient` now implement those contracts; the new factory methods return contract-typed clients carrying the exact config/language, recorder and workspace id, with all existing method bodies and constructor signatures untouched.
- `PostsyncerClientFactory` and `SocialreinsClientFactory` are stateless bindings in `AppServiceProvider` (`bind(Contract::class, Factory::class)`, no `CurrentWorkspace` closure), proved resolvable with no current workspace.
- `ProviderClientContractTest` adds 5 tests: instance-of both contracts, exact argument pass-through, and queue-context container resolution + derivation.
- Golden baseline and all publish-path suites stay green except the one known pre-existing Windows `/dev/null proc_open` failure; full `phpstan` (0 errors) and `pint --test --dirty` pass.

## Task Commits

Each task was committed atomically:

1. **Task 1: End-to-end contract seam — interfaces and concrete clients wired to factory methods** — `203fa20` (feat)
2. **Task 2: Bind stateless factories in AppServiceProvider and prove queue-safe resolution** — `2bcb012` (feat)

**Plan metadata:** `docs(02-02): complete publish path contracts plan` — recorded by the commit of this SUMMARY file.

## Files Created/Modified

- `app/Contracts/PostsyncerClientContract.php` — narrow PostSyncer interface with `forConfig` (created)
- `app/Contracts/SocialreinsClientContract.php` — narrow SocialReins interface with `forLanguage` (created)
- `app/Support/Postsyncer/PostsyncerClient.php` — `implements` declaration + `forConfig()` (modified)
- `app/Support/Socialreins/SocialreinsClient.php` — `implements` declaration + `forLanguage()` (modified)
- `tests/Unit/Support/Postsyncer/ProviderClientContractTest.php` — contract, pass-through and worker-resolution suite (created)
- `app/Support/Postsyncer/PostsyncerClientFactory.php` — stateless container factory (created)
- `app/Support/Socialreins/SocialreinsClientFactory.php` — stateless per-language container factory (created)
- `app/Providers/AppServiceProvider.php` — two stateless contract bindings (modified)

## Decisions Made

- Kept the contracts narrow to live publish call sites; no method was added speculatively for a second consumer (D-12).
- Used plain `bind()` lines rather than the Pexels `CurrentWorkspace` closure so queue-worker resolution cannot abort (Pitfall 3, T-2-03 mitigated).
- The factory methods construct a new instance from exactly the passed arguments rather than mutating the injected base client — no shared mutable per-language state.
- Factory shells hold a blank config solely to satisfy container construction; they never resolve workspace state and are never used for provider calls. Real clients come from `forConfig()`/`forLanguage()`.
- No `app/Actions/` change: seam injection into the four Actions remains Plan 03 (D-15).

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] Stateless factories could not implement the full contracts**
- **Found during:** Task 2 (first verification run)
- **Issue:** PHP and PHPStan reject a concrete class that implements an interface without all its methods. The plan's "factory implements contract" plus "contract declares provider methods" is impossible for a class holding no config: `PostsyncerClientFactory` and `SocialreinsClientFactory` threw a fatal "contains 5 abstract methods" / "contains 2 abstract methods" error.
- **Fix:** Each factory extends its concrete client (inheriting the full publish method surface) while overriding only `forConfig()`/`forLanguage()`, and constructs the shell with a blank config (`PostsyncerConfig::fromArray([])`, `SocialreinsConfig::fromWorkspace(new Workspace)` plus an empty language). The shell never touches `CurrentWorkspace`, and returned clients are built with `new PostsyncerClient`/`new SocialreinsClient`, never `new self`. Contract signatures, the `bind(Contract::class, Factory::class)` pattern, and worker safety are unchanged.
- **Files modified:** `app/Support/Postsyncer/PostsyncerClientFactory.php`, `app/Support/Socialreins/SocialreinsClientFactory.php`
- **Verification:** Task 2's four verify commands all exit 0; full PHPStan 0 errors; queue-resolution test passes.
- **Committed in:** `2bcb012` (Task 2 commit)

**2. [Rule 1 - Style] Pint removed a superfluous PHPDoc tag in the new test**
- **Found during:** Task 1 (pre-commit Pint check)
- **Issue:** `/** @return mixed */` on a method already declared `: mixed` triggered `no_superfluous_phpdoc_tags` / `no_empty_phpdoc`.
- **Fix:** Ran Pint on the single test file; re-ran `pint --test --dirty` and all Task 1 verifies, all green.
- **Files modified:** `tests/Unit/Support/Postsyncer/ProviderClientContractTest.php`
- **Verification:** `pint --test --dirty` passed; contract test 4 passed then, 5 passed after Task 2 extension.
- **Committed in:** `203fa20` (Task 1 commit)

---

**Total deviations:** 2 auto-fixed (2 Rule 1 correctness/style)
**Impact on plan:** No scope creep and no behavior change. Both fixes were necessary to make the plan's factory-binding shape valid PHP and to keep the style gate green.

## Issues Encountered

- The broad publish-path run (`tests/Unit/Actions/Postsyncer`, `tests/Unit/Support/Postsyncer`, `tests/Unit/Support/Socialreins`, `tests/Unit/Actions/Socialreins`, `tests/Feature/Socialreins`) reported 462/463 passed. The sole error is the known pre-existing Windows-only `proc_open(/dev/null)` failure in `PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer` (line 623); no new failure was introduced by this plan.
- PHP startup emits missing `pdo_firebird` and SNMP MIB warnings on every invocation — pre-existing environment noise; no action taken.

## User Setup Required

None — no external service configuration required. The dedicated PostgreSQL test DB was reachable throughout; no new credentials or env vars were introduced.

## Next Phase Readiness

- Plan 03 can constructor-inject the two contracts into `PublishPostAction`, `PublishVideoAction`, `PublishToSocialreinsAction` and `SyncScheduledPostsAction` with concrete defaults, keeping direct `new Action(...)` call sites working (Pitfall 4).
- Blocker/process gate: per D-16 and CLAUDE.md, PR 1a must wait for Harun's explicit in-chat go before merge; Plan 03 does not start until that go is recorded and the suites are green (D-14/D-15).

## Self-Check: PASSED

- All eight plan files exist on disk; both task commits (`203fa20`, `2bcb012`) are ancestors of HEAD.
- No stub/TODO/FIXME patterns in the created or modified files.
- No file under `app/Actions/` was modified; pre-existing working-tree changes were left untouched.
- STATE.md / ROADMAP.md / REQUIREMENTS.md were not modified by this plan.

---
*Phase: 02-publish-path-decomposition*
*Completed: 2026-11-30*
