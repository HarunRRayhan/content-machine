# Phase 1 — UI Review

**Audited:** 2026-11-29
**Baseline:** `01-UI-SPEC.md` (approved 2026-11-22) + `01-CONTEXT.md`, 5 PLAN.md / 5 SUMMARY.md
**Screenshots:** not captured (no dev server on localhost:3000/5173/8080 — code-only audit)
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
| 6. Experience Design | 2/4 | Documented error state is wired to Inertia's validation-only `onError`, so it cannot render on a 500/network failure. |

**Overall: 16/24**

---

## Top 3 Priority Fixes

1. **Error state is unreachable under its stated trigger** — *WARNING (high)* — On an aggregate-load 500 or network error, the user sees dimmed/stale metrics with no alert and no Retry. Inertia resolves visit `onError` only when response props contain `errors` (validation); HTTP exceptions route to `onHttpException` and network failures to `onNetworkError` (`node_modules/@inertiajs/core/dist/index.js:2923-2927,4081-4085`). Fix: pass `onHttpException: () => setLoadFailed(true)` and `onNetworkError: () => setLoadFailed(true)` alongside `onError` in `router.get` at `index.tsx:95-109`; keep `onFinish` resetting `reloading`.
2. **Net-new spacing ignores the declared scale** — *WARNING* — `.obs-*` rules introduce 2px (`studio.css:3282,3289,3317,3365,3446,3450`), 6px (`:3372`), 10px (`:3289`), 12px (`:3386,3388`), 18px (`:3450`), 20px (`:3282,3360`) and 26px (`:3317`). The contract says net-new spacing on this surface uses only 4/8/16/24/32/48/64 (`UI-SPEC.md:99-102`); existing studio paddings are grandfathered, these are not. Fix: map to 8/16/24/32px tokens (e.g. `margin: 0 8px 24px`, `padding: 32px 16px`).
3. **Three off-scale font sizes** — *WARNING* — `.obs-empty h3` 15px (`studio.css:3370`), `.obs-empty p` 13.5px (`:3378`), `.obs-cap` 11px (`:3444`) break the contract's "exactly 3–4 sizes" 14/12/18/28px scale (`UI-SPEC.md:106-118`). Fix: 18px / 14px / 12px respectively.

---

## Detailed Findings

### Pillar 1: Copywriting (4/4)

All copy-contract strings verified verbatim: page lead `index.tsx:122-124`; period labels `Today`/`7 days`/`30 days`/`90 days` `:35-40`; count labels `Published`/`Failed`/`Retries`/`Lease expiries` `:175,183,187,191`; empty-page heading/body `:236-240`; outcomes-empty `:244-245`; zero-attempt em dash + visually hidden "No attempts" `:51-53,206-207`; error heading/body + "Retry" `:148-159`; cap note `:299`; home card labels `home.tsx:98,118,129,140`. Sidebar "Observability" with `Activity` immediately after Dashboard (`app-sidebar.tsx:3,56-66`). No generic labels ("Submit"/"Click Here"/"OK"), no exclamation marks, no forms or CTAs — page is read-only as required. Minor: the pill map declares "Retrying"/"Lease expired" (`index.tsx:47-48`) but `recent_outcomes` carries only finalize outcomes, so those two labels are never rendered; retries/lease expiries are reported via count tiles only.

### Pillar 2: Visuals (3/4)

Focal point is the 28px serif rate figure + full-width 12px stacked bar (`index.tsx:195-232`, `studio.css:3325-3357`), followed by four count tiles and a ≤20-row list — hierarchy by size/weight/color is explicit in markup and CSS. `.tabbar` active state is a raised tile, not an accent fill (`studio.css:147-152`), per contract. No icon-only buttons are introduced; every button carries text and an `aria-label` (`index.tsx:131-140`). WARNING: `OutcomePill` returns `null` for null/unknown outcomes (`index.tsx:76-83`), leaving an empty slot in the outcome row's side column — inconsistent row rhythm on partial data. Screenshots unavailable, so visual balance and dark-mode appearance are `needs_human_review: true`.

### Pillar 3: Color (3/4)

All net-new color declarations use CSS variables: semantic stat/pill mapping `s-succeeded→--good`, `s-failed→--bad`, `s-warn→--warn` (`studio.css:3292-3302`), pills `st-succeeded/st-failed/st-retrying/st-lease→--good/--bad/--warn/--info` (`:3466-3488`), bar segments `--good`/`--bad` (`:3351-3357`), zero-figure `--ink-faint` (`:3334-3336`). Grep found **zero raw hex/rgb values in the three modified TSX files**; no new hex in the `.obs-*` block. Accent is not used for success/failure data. WARNING: rendered 60/30/10 distribution and dark-mode pill/bar contrast cannot be verified without screenshots — `needs_human_review: true`.

### Pillar 4: Typography (2/4)

Contract-conformant: `.obs-section-h` 18px/600 (`studio.css:3285-3289`), `.obs-rate-n` 28px/600 display (`:3325-3330`), body 14px and mono label 12px in outcomes (`:3400,3415,3425`), weights limited to 400/600. Deviations: 15px empty heading (`:3370`), 13.5px empty body (`:3378`), 11px cap note (`:3444`). The 13px timestamp (`:3437`) is explicitly specified in the page contract (`UI-SPEC.md:212-213`) but makes the "exactly 3–4 sizes" claim internally inconsistent — informational, not counted against the implementation.

### Pillar 5: Spacing (2/4)

Scale-conformant values also present: `gap: 16px` (`:3316`), `gap: 4px` (`:3394,3433`), `padding: 32px` (`:3360`), `margin-top: 8px` (`:3460`). However the net-new rules listed in Top Fix 2 use off-scale values repeatedly, including 2px horizontal margins on six separate rules. The grid change `repeat(auto-fit, minmax(240px, 1fr))` (`:1580`) is correct per D-17. No arbitrary Tailwind bracket values in the modified TSX.

### Pillar 6: Experience Design (2/4)

Present and correct: 60% opacity dim with layout preserved via `onStart`/`onFinish` (`index.tsx:102-103`, `studio.css:3304-3311`), empty and outcomes-empty states (`:234-246`), sr-only "No attempts" (`:206-207`), `title` attributes on truncated id/title with human-id fallback (`:256-273`), cap note only at 20 rows (`:297-301`), no destructive actions. WARNING (high): the error alert at `:145-163` is driven exclusively by `onError` (`:104-107`), which Inertia fires only for validation-error props — a 500 or network failure takes `onHttpException`/`onNetworkError` and leaves the alert unreachable (evidence in Top Fix 1). Minor: `role="tablist"`/`role="tab"` (`:126-142`) lack `aria-controls`, a `tabpanel`, and arrow-key roving focus (the spec required only `aria-selected` + `aria-label`, so this is polish, not a contract miss).

---

## Files Audited

- `resources/js/pages/observability/index.tsx` (312 lines — full page contract)
- `resources/js/pages/dashboard/home.tsx` (281 lines — Publish health card)
- `resources/js/components/app-sidebar.tsx` (215 lines — nav entry)
- `resources/css/studio.css` (net-new obs/pill/stat block at lines 3279-3493 + dash-grid change at 1577-1589)
- Context: `01-UI-SPEC.md`, `01-CONTEXT.md`, all 5 PLAN.md and 5 SUMMARY.md files

**Registry audit:** `components.json` present (shadcn new-york, vendored kit); UI-SPEC Registry Safety declares third-party registries as "none" — 0 third-party blocks checked, no flags. No Registry Safety section required.

**Frontend gates re-run:** `tsc --noEmit` exit 0; `eslint . --ignore-pattern ".claude/**" --ignore-pattern ".opencode/**"` exit 0; `prettier --check` on all four files exit 0. Backend tests not re-run by this audit (phase summaries report 1636/1639 with 3 documented Windows-platform-only failures).
