---
phase: 01-publish-observability-monitoring
plan: 06
subsystem: observability
tags: [inertia, react, error-state, partial-reload, node-test, gap-closure]

# Dependency graph
requires:
  - phase: 01-05 (observability dashboard)
    provides: observability/index.tsx with the loadFailed state, inline "Could not load publish metrics." alert + Retry, URL-state period selector, only:['metrics'] partial reload and 60%-opacity dim
  - phase: 01-01/01-02/01-03/01-04 (publish instrumentation, watchdog, Sentry)
    provides: no direct code dependency; the publish log channel named by the alert body is configured by 01-01
provides:
  - buildPeriodReloadOptions: pure options builder that converges onError, onHttpException and onNetworkError onto one loadFailed setter; onHttpException returns false to suppress Inertia's generic HTTP dialog
  - node:test behavioral suite (zero new deps, Node 24 native TS stripping) proving every failure channel sets loadFailed, the dim-only success path, the partial-reload options contract and page wiring
  - WR-01 gap closure: the documented inline alert + Retry is reachable on HTTP 4xx/5xx and network failures instead of being dead code
affects: [OBS-03 verification, phase-01 re-verification, observability page error state]

# Actuals (#2632) — pairs with the plan's estimate (26,000 tokens) on the same chars/4 scale
actuals:
  tokens: 4378        # 17513 chars / 4 over the 3 files changed
  tasks: 2
  commits: 2
  plan_head_before: 96a92108774f00b7ae65892b5143821e14cabd79
  plan_head_after: 15617fa54f0626faf15d82755f580a89961489eb

# Tech tracking
tech-stack:
  added: []
  patterns:
    - "All Inertia failure channels (validation onError, HTTP onHttpException, transport onNetworkError) converge on one loadFailed state setter; onHttpException returns false so only the documented inline alert is shown"
    - "Pure options builder takes url + setters as parameters, keeping URL construction in the page component and the helper dependency-free (local structural type, no VisitOptions import)"
    - "node:test with Node 24 native TypeScript type stripping gives behavioral coverage of a .ts frontend helper with zero new packages (no vitest/jest)"

key-files:
  created:
    - resources/js/pages/observability/reload-options.ts
    - resources/js/pages/observability/reload-options.test.mjs
  modified:
    - resources/js/pages/observability/index.tsx

key-decisions:
  - "Local PeriodReloadOptions structural type instead of importing Inertia VisitOptions — avoids generic coupling; callback shapes remain structurally assignable to router.get's options"
  - "url is accepted by the helper but deliberately not embedded in the options object (void url marks it intentionally unused); index.url() is evaluated once in switchPeriod and passed both as router.get's first argument and to the helper, matching the plan's key_links and DRY rule 4"
  - "onHttpException returns false — suppresses the generic Inertia HTTP dialog without fabricating success; the failure still drives the inline alert"
  - "The alert block at 145-163 (condition, exact copy, Retry calling switchPeriod(metrics.period)) is byte-unchanged; only the failure wiring moved"
  - "Verification used the CI-equivalent eslint command with local-tooling ignores instead of plain npm run lint:check (see Issues Encountered) — no source or dependency change"

patterns-established:
  - "Pure failure-wiring helper + node:test source-assertion: behavioral proof of frontend state transitions with no bundler, DOM renderer or test-framework dependency"

requirements-completed: [OBS-03]

coverage:
  - id: D1
    description: "Every period-reload failure channel (HTTP 4xx/5xx, network, validation errors) sets loadFailed=true and clears the reloading dim; onHttpException returns false to suppress Inertia's generic dialog"
    requirement: OBS-03
    verification:
      - kind: unit
        ref: "resources/js/pages/observability/reload-options.test.mjs#onHttpException sets loadFailed, clears reloading, and suppresses the generic dialog; #onNetworkError sets loadFailed and clears reloading; #onError sets loadFailed and clears reloading"
        status: pass
      - kind: unit
        ref: "node --test resources/js/pages/observability/reload-options.test.mjs -> 6 tests, 0 fail, 0 skip, 0 todo, exit 0"
        status: pass
    human_judgment: false
  - id: D2
    description: "Successful reload path and partial-reload contract are preserved: onStart/onFinish only toggle reloading, only=['metrics'] with preserveState/preserveScroll true, and index.tsx consumes the helper and renders the alert from loadFailed"
    requirement: OBS-03
    verification:
      - kind: unit
        ref: "resources/js/pages/observability/reload-options.test.mjs#onStart and onFinish only toggle reloading and never touch loadFailed; #the partial-reload options contract is preserved; #the observability page consumes the helper and renders the alert from loadFailed"
        status: pass
      - kind: other
        ref: "npm run types:check, CI-equivalent eslint (exit 0), npm run build (exit 0), prettier --check on observability/ -> pass"
        status: pass
    human_judgment: false
  - id: D3
    description: "A real forced HTTP 500 and a real offline/network failure on the period switch visibly render the inline alert with exact copy and a working Retry in the browser"
    requirement: OBS-03
    verification: []
    human_judgment: true
    rationale: "The node:test suite proves the state wiring and the source assertion proves the alert consumes it, but rendered behavior under an actual Injected 500/network failure needs a browser; this remains part of the phase's documented visual/interaction human pass (01-VERIFICATION.md)."

# Metrics
duration: 12 min
started: 2026-11-29T09:48:00Z
completed: 2026-11-29T10:00:02Z
status: complete
---

# Phase 01 Plan 6: Observability Failed-Load Error Wiring Summary

**All three Inertia failure channels now drive one inline "Could not load publish metrics." alert with a working Retry — a pure `buildPeriodReloadOptions` helper plus a zero-dependency `node:test` suite close WR-01 without touching the page's copy, styling or dependencies.**

## Performance

- **Duration:** 12 min (2026-11-29T09:48:00Z → 2026-11-29T10:00:02Z)
- **Started:** 2026-11-29T09:48:00Z
- **Completed:** 2026-11-29T10:00:02Z
- **Tasks:** 2/2
- **Files modified:** 3 (2 created, 1 modified)

## Accomplishments
- The observability period switch no longer wires validation-only `onError`: HTTP 4xx/5xx (`onHttpException`), network failures (`onNetworkError`) and validation errors (`onError`) all call `setReloading(false)` then `setLoadFailed(true)`, making the previously dead inline alert reachable for the failure it was built for
- `onHttpException` returns `false`, suppressing Inertia's generic HTTP dialog so the operator sees the documented UI-SPEC copy and Retry instead
- The success path is unchanged: `only: ['metrics']`, `preserveState`/`preserveScroll`, 60%-opacity `is-reloading` dim, and `index.url()` URL-state semantics are preserved; the alert block and its copy are byte-unchanged
- A zero-dependency `node:test` file (6 cases, no skips/todos) proves each failure channel, the false return, the dim-only success path, the partial-reload contract and the page's consumption of the helper/alert state — Node 24 strips the `.ts` helper natively, so no package, loader or transform was added

## Task Commits

Each task was committed atomically:

1. **Task 1: Route HTTP/network failures to the inline alert state** - `1015195` (feat) — pure `reload-options.ts` helper + `index.tsx` rewiring; frontend gates green
2. **Task 2: Behavioral test — every failure channel reaches the alert state** - `15617fa` (test) — 6 `node:test` cases; suite, eslint, prettier green

**Plan metadata:** committed last by the orchestrator (tracking writes owned upstream).

## Files Created/Modified
- `resources/js/pages/observability/reload-options.ts` — pure `buildPeriodReloadOptions(url, setReloading, setLoadFailed)`; local structural option/setter types; the single place all three failure channels converge and the generic dialog is suppressed
- `resources/js/pages/observability/reload-options.test.mjs` — `node:test` + `node:assert/strict` behavioral suite (HTTP/network/validation, false return, start/finish dim-only, partial-reload options, source wiring assertion)
- `resources/js/pages/observability/index.tsx` — imports the helper and calls `router.get(url, {}, buildPeriodReloadOptions(url, setReloading, setLoadFailed))`; `setLoadFailed(false)` at the start of `switchPeriod` and the alert/Retry markup unchanged

## Decisions Made
- Kept the helper dependency-free with a local structural type rather than importing Inertia's generic `VisitOptions`; the zero-arg callbacks stay structurally assignable to the SDK's callback signatures (verified against `@inertiajs/core/types/types.d.ts` and the dispatch at `dist/index.js:2899-2928, 2972-2977`)
- Evaluated `index.url({ query: { period } })` once into a local `url` and passed it to both `router.get` and the helper — matches the plan's `key_links` (`router.get(url, {}, buildPeriodReloadOptions(url, ...))`) and avoids evaluating URL construction twice; the helper accepts `url` but intentionally keeps it out of the returned options object
- Did not modify the alert block, copy, styling, `package.json`, or any Inertia version — the fix is confined to failure wiring plus tests

## Deviations from Plan

None — no unplanned source changes or scope creep. All three verify gates and the behavioral suite pass; the alert markup is byte-identical to the pre-plan file. Two execution/environment notes are recorded under Issues Encountered.

## Issues Encountered
- **Lint command substitution (verification only):** plain `npm run lint:check` in this workspace reports tens of thousands of false-positive errors from untracked local tooling folders (`.claude/**`, `.opencode/**`, `.planning/**`) that do not exist in CI. Used the CI-equivalent `node_modules/.bin/eslint . --ignore-pattern ".claude/**" --ignore-pattern ".opencode/**" --ignore-pattern ".planning/**"` (exit 0), matching the 01-05 precedent and orchestrator notes. No source or dependency change resulted.
- **Prettier:** the first draft of the new test file failed `prettier --check`; fixed with `prettier --write`, then re-ran `node --test` and eslint (both green) and `prettier --check resources/js/pages/observability/` (pass).
- **`gsd_run` CLI absent in this runtime:** the step-0 commit guard was applied manually (symbolic HEAD present, branch `main`, `git.allow_default_branch_commits: true`, `SEQUENTIAL=true`, no worktree) and every commit used normal hooks — no `--no-verify`.
- No PHP/Pest runs were needed: this plan touches frontend files only, so the targeted frontend gates from the plan were used instead of the full backend suite.

## User Setup Required

None — no external service configuration or new dependency added.

## Next Phase Readiness
- WR-01 is closed at the code/behavioral level: HTTP/network/validation failures now render the inline alert with exact copy and Retry, and the generic dialog is suppressed; OBS-03's failed-load truth is no longer orphaned.
- Re-verification of phase 01 can now mark the failed-metrics-load truth as proven by the `node:test` suite (D1/D2); the remaining human item is the real-browser forced-failure/visual pass (D3) already listed in 01-VERIFICATION.md, plus the unrelated user-deferred OBS-04 Sentry delivery.
- Tracking writes (STATE.md, ROADMAP.md, REQUIREMENTS.md) and the final metadata commit are owned by the orchestrator per dispatch instructions and were not touched here.

## Self-Check: PASSED

- All 3 changed files verified present on disk (`Test-Path`): `index.tsx`, `reload-options.ts`, `reload-options.test.mjs`.
- Both task commits verified as ancestors of HEAD (`1015195`, `15617fa`); ledger `96a9210..15617fa` measures 2 commits.
- Plan verifications re-run green: `node --test reload-options.test.mjs` 6/6 pass (0 fail/skip/todo), `npm run types:check` pass, CI-equivalent eslint exit 0, `prettier --check resources/js/pages/observability/` pass, `npm run build` exit 0, `git diff` confirms only the import + `switchPeriod` changed and the alert block at 145-163 is byte-unchanged.
- No new dependency in `package.json`/`composer.json`; no tracked-file deletions in either task commit.

---
*Phase: 01-publish-observability-monitoring*
*Completed: 2026-11-29*
