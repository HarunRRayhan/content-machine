# Phase 1 — UI Review

**Audited:** 2026-11-29 (re-audited 2026-11-29 after plan 01-06 gap closure)
**Baseline:** `01-UI-SPEC.md` (approved 2026-11-22) + `01-CONTEXT.md`, 8 PLAN.md / 8 SUMMARY.md
**Screenshots:** not captured (no dev server on localhost:3000/5173/8080 — code-only audit; re-checked this run)
**Interaction captures:** off (`workflow.ui_interaction_capture` is false)
**Audit mode:** inline auditor role (subagent tool unavailable in this runtime)

---

## Pillar Scores

| Pillar | Score | Key Finding |
|--------|-------|-------------|
| 1. Copywriting | 4/4 | Every declared string is present verbatim; no generic labels or CTAs. |
| 2. Visuals | 3/4 | Clear focal point and hierarchy in markup; a null/unknown outcome leaves an empty pill slot. |
| 3. Color | 3/4 | Token-only, semantically correct map; rendered 60/30/10 and dark-mode contrast unverified. |
| 4. Typography | 2/4 | Three net-new off-scale sizes (11px, 13.5px, 15px) against the declared 14/12/18/28 scale. |
| 5. Spacing | 2/4 | Net-new `.obs-*` rules use 2/6/10/12/18/20/26px, outside the declared 4/8/16/24/32/48/64 scale. |
| 6. Experience Design | 3/4 | Previously unreachable error state is now wired to all three Inertia failure channels and covered by 6 behavioral tests; only tab-a11y/rhythm polish remains. |

**Overall: 17/24** (was 16/24 — Pillar 6 +1 after the 01-06 gap closure; all other pillar scores unchanged)

---

## Top 3 Priority Fixes

1. **Net-new spacing ignores the declared scale** — *WARNING* — `.obs-*` rules introduce 2px (`studio.css:3282,3289,3317,3365,3446,3450`), 6px (`:3372`), 10px (`:3289`), 12px (`:3386,3388`), 18px (`:3450`), 20px (`:3282,3360`) and 26px (`:3317`). The contract says net-new spacing on this surface uses only 4/8/16/24/32/48/64 (`UI-SPEC.md:99-102`); existing studio paddings are grandfathered, these are not. Fix: map to 8/16/24/32px tokens (e.g. `margin: 0 8px 24px`, `padding: 32px 16px`).
2. **Three off-scale font sizes** — *WARNING* — `.obs-empty h3` 15px (`studio.css:3370`), `.obs-empty p` 13.5px (`:3378`), `.obs-cap` 11px (`:3444`) break the contract's "exactly 3–4 sizes" 14/12/18/28px scale (`UI-SPEC.md:106-118`). Fix: 18px / 14px / 12px respectively.
3. **Tab a11y and empty-pill rhythm remain advisory polish** — *ADVISORY* — `role="tablist"`/`role="tab"` (`index.tsx:118-135`) carry `aria-selected` + `aria-label` but no `aria-controls`, `tabpanel` or arrow-key roving focus; `OutcomePill` returns `null` for null/unknown outcomes (`:76-83`), leaving an empty right column on partial data. UI-SPEC required only `aria-selected` + `aria-label`, so neither is a contract miss — no blocker.

**Resolved since the previous audit (was priority fix #1, *WARNING (high)*):** the unreachable error state is now fixed and behaviorally tested (see Gap-Closure Verification). No blocker or high-severity warning remains; all outstanding items are warnings/advisories only.

---

## Detailed Findings

### Pillar 1: Copywriting (4/4)

All copy-contract strings verified verbatim: page lead `index.tsx:114-116`; period labels `Today`/`7 days`/`30 days`/`90 days` `:35-40`; count labels `Published`/`Failed`/`Retries`/`Lease expiries` `:167,175,179,183`; empty-page heading/body `:227-232`; outcomes-empty `:236-237`; zero-attempt em dash + visually hidden "No attempts" `:51-53,199-200`; error heading/body + "Retry" `:137-155`; cap note `:291`; home card labels `home.tsx:98,118,129,140`. Line numbers shifted ~7 up after the 01-06 helper import/wiring change; strings themselves are byte-unchanged. Sidebar "Observability" with `Activity` immediately after Dashboard (`app-sidebar.tsx:3,56-66`). No generic labels ("Submit"/"Click Here"/"OK"), no exclamation marks, no forms or CTAs — page is read-only as required. Minor: the pill map declares "Retrying"/"Lease expired" (`index.tsx:47-48`) but `recent_outcomes` carries only finalize outcomes, so those two labels are never rendered; retries/lease expiries are reported via count tiles only.

### Pillar 2: Visuals (3/4)

Focal point is the 28px serif rate figure + full-width 12px stacked bar (`index.tsx:187-224`, `studio.css:3325-3357`), followed by four count tiles and a ≤20-row list — hierarchy by size/weight/color is explicit in markup and CSS. `.tabbar` active state is a raised tile, not an accent fill (`studio.css:147-152`), per contract. No icon-only buttons are introduced; every button carries text and an `aria-label` (`index.tsx:131-140`). WARNING: `OutcomePill` returns `null` for null/unknown outcomes (`index.tsx:76-83`), leaving an empty slot in the outcome row's side column — inconsistent row rhythm on partial data. Screenshots unavailable, so visual balance and dark-mode appearance are `needs_human_review: true`.

### Pillar 3: Color (3/4)

All net-new color declarations use CSS variables: semantic stat/pill mapping `s-succeeded→--good`, `s-failed→--bad`, `s-warn→--warn` (`studio.css:3292-3302`), pills `st-succeeded/st-failed/st-retrying/st-lease→--good/--bad/--warn/--info` (`:3466-3488`), bar segments `--good`/`--bad` (`:3351-3357`), zero-figure `--ink-faint` (`:3334-3336`). Grep found **zero raw hex/rgb values in the three modified TSX files**; no new hex in the `.obs-*` block. Accent is not used for success/failure data. WARNING: rendered 60/30/10 distribution and dark-mode pill/bar contrast cannot be verified without screenshots — `needs_human_review: true`.

### Pillar 4: Typography (2/4)

Contract-conformant: `.obs-section-h` 18px/600 (`studio.css:3285-3289`), `.obs-rate-n` 28px/600 display (`:3325-3330`), body 14px and mono label 12px in outcomes (`:3400,3415,3425`), weights limited to 400/600. Deviations: 15px empty heading (`:3370`), 13.5px empty body (`:3378`), 11px cap note (`:3444`). The 13px timestamp (`:3437`) is explicitly specified in the page contract (`UI-SPEC.md:212-213`) but makes the "exactly 3–4 sizes" claim internally inconsistent — informational, not counted against the implementation.

### Pillar 5: Spacing (2/4)

Scale-conformant values also present: `gap: 16px` (`:3316`), `gap: 4px` (`:3394,3433`), `padding: 32px` (`:3360`), `margin-top: 8px` (`:3460`). However the net-new rules listed in Top Fix 2 use off-scale values repeatedly, including 2px horizontal margins on six separate rules. The grid change `repeat(auto-fit, minmax(240px, 1fr))` (`:1580`) is correct per D-17. No arbitrary Tailwind bracket values in the modified TSX.

### Pillar 6: Experience Design (3/4)

Present and correct: 60% opacity dim with layout preserved via `onStart`/`onFinish` (now in `reload-options.ts:39-40`, consumed at `index.tsx:97-101`; `studio.css:3304-3311`), empty and outcomes-empty states (`index.tsx:234-246`), sr-only "No attempts" (`:206-207`), `title` attributes on truncated id/title with human-id fallback (`:256-273`), cap note only at 20 rows (`:297-301`), no destructive actions. **Previously flagged high warning is resolved:** the inline alert at `index.tsx:137-155` renders from `loadFailed`, which `buildPeriodReloadOptions()` (`reload-options.ts:26-56`) now sets on all three Inertia channels — `onError`, `onHttpException` and `onNetworkError`. `onHttpException` returns `false` to suppress Inertia's generic dialog while still showing the documented copy and working Retry; `switchPeriod` clears `loadFailed` first (`:95`). Six `node:test` cases prove each channel, the dim-only success path, the `only:['metrics']` contract and the page's consumption of the helper; `types:check` (exit 0), CI-equivalent eslint and build were green in the plan and re-checked for types this run. Remaining advisory only: `role="tablist"`/`role="tab"` (`:118-135`) lack `aria-controls`, a `tabpanel` and arrow-key roving focus (the spec required only `aria-selected` + `aria-label`, so this is polish, not a contract miss), and a null/unknown outcome leaves an empty pill slot (`:76-83`). Actual browser rendering under a forced 500/network failure remains `needs_human_review: true` — part of the phase's documented visual pass, not a code defect.

---

## Gap-Closure Verification (01-06 re-audit, 2026-11-29)

The one high-severity finding from the previous review was verified fixed in code, not just documented:

| Prior finding | Fix landed | Evidence re-run this audit | Verdict |
|---|---|---|---|
| Error alert unreachable — `onError` is validation-only, so a 500/network failure showed stale dimmed metrics with no alert or Retry | `1015195` + `15617fa`: new pure `buildPeriodReloadOptions()` in `resources/js/pages/observability/reload-options.ts`, wired from `index.tsx:97-101` | `node --test resources/js/pages/observability/reload-options.test.mjs` → **6/6 pass**: `onHttpException` sets `loadFailed` and returns false, `onNetworkError` sets `loadFailed`, `onError` regression guard, `onStart`/`onFinish` stay dim-only, partial-reload contract preserved, and a source assertion confirms the page consumes the helper and renders `loadFailed &&`. `npm run types:check` exit 0. | **RESOLVED** — Pillar 6 raised 2/4 → 3/4 |

The fix was confined to failure wiring: the alert block, exact UI-SPEC copy, Retry handler and styling are unchanged, and no dependency was added. Remaining advisory findings (spacing scale, three off-scale font sizes, tab-a11y/rhythm polish, and unverified rendered dark-mode/forced-failure behavior) are recorded above and do not break the flow.

---

## Files Audited

- `resources/js/pages/observability/index.tsx` (full page contract; period-reload wiring changed after the prior audit)
- `resources/js/pages/observability/reload-options.ts` (new pure failure-channel options helper)
- `resources/js/pages/observability/reload-options.test.mjs` (new 6-case `node:test` suite)
- `resources/js/pages/dashboard/home.tsx` (281 lines — Publish health card)
- `resources/js/components/app-sidebar.tsx` (215 lines — nav entry)
- `resources/css/studio.css` (net-new obs/pill/stat block at lines 3279-3493 + dash-grid change at 1577-1589)
- Context: `01-UI-SPEC.md`, `01-CONTEXT.md`, all 8 PLAN.md and 8 SUMMARY.md files

**Registry audit:** `components.json` present (shadcn new-york, vendored kit); UI-SPEC Registry Safety declares third-party registries as "none" — 0 third-party blocks checked, no flags. No Registry Safety section required.

**Frontend gates re-run (this audit):** `npm run types:check` (`tsc --noEmit`) exit 0. Plan 01-06 also ran CI-equivalent eslint and `npm run build` green; `node --test` 6/6 green. Backend full suite re-run this audit: 1651 tests / 1648 passed with only the 3 documented Windows-platform-only failures (symlink ×2, `proc_open(/dev/null)` ×1). No dev server on 3000/5173/8080 and interaction capture is off, so rendered color/spacing/dark-mode remain `needs_human_review: true`.
