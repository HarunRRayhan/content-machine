---
status: diagnosed
trigger: "Investigate issue: obs-outcome-title-truncation (Phase 01, content-machine)"
created: 2026-11-30T00:00:00Z
updated: 2026-11-30T00:00:00Z
---

## Current Focus

hypothesis: CONFIRMED — UAT gap G-01-2 is a false positive: the Playwright check selected the wrong DOM element (`.obs-outcome-main`, a flex-column container holding title + meta subline) instead of the actual title element (`.obs-outcome-title`), which already has nowrap/hidden/ellipsis and a `title` attribute.
test: Static verification — read CSS rule, JSX markup, UAT gap artifact, git history, and independent UI review; no dev server available for live re-measurement.
expecting: Product code implements the long-text contract; the reported computed styles are the browser defaults for the un-styled container, and the 41px height is the container's two children (title + meta), not a wrapped title.
next_action: "Close G-01-2 as a false positive and correct the Playwright assertion to inspect `.obs-outcome-title`. No product source change is required."
reasoning_checkpoint:
  hypothesis: "The truncation failure is a verification defect (wrong selector), not a product defect — `.obs-outcome-main` is the container; truncation lives on its child `.obs-outcome-title`."
  confirming_evidence:
    - ".studio-page .obs-outcome-title (studio.css:3414-3421) sets overflow:hidden, text-overflow:ellipsis, white-space:nowrap."
    - "index.tsx:254-266 renders the title in a child span with className='obs-outcome-title' and a full-value `title` attribute; UAT artifact claim 'title span carries only the obs-outcome-main class' is factually wrong."
    - "Playwright's reported computed values (white-space:normal, overflow:visible, text-overflow:clip) are exactly the browser defaults for `.obs-outcome-main`, which sets none of them."
    - "41px height = one-line title (~24px) + 2px gap + meta subline (~15px); a nowrap title cannot wrap to 2 lines."
  falsification_test: "If `.obs-outcome-title` lacked nowrap/hidden/ellipsis or the title attribute, the product would genuinely be broken and this hypothesis would be wrong. Direct source inspection disproves that."
  fix_rationale: "No source fix needed. The minimal correction is to the verification: assert against `.obs-outcome-title`, and close G-01-2 as false positive."
  blind_spots: "No live browser re-measurement (no dev server); conclusion rests on source + CSS semantics. A future CSS override of `.obs-outcome-title` was checked for and not found."
  candidate_causes:
    - "code: missing/incorrect truncation rule on the title span — ELIMINATED (rule exists at studio.css:3414-3421)."
    - "config/test: Playwright assertion targets the container `.obs-outcome-main` instead of `.obs-outcome-title` — CONFIRMED."
  and_gate: "No — a single cause (wrong selector in the verification) fully explains all reported observations."

## Symptoms

expected: `.studio-page .obs-outcome-main` title truncates to one line with CSS ellipsis, plus a `title` attribute carrying the full value.
actual: Playwright measured the title element at 41px height / 24px line-height = 2 lines; computed `white-space: normal`, `overflow: visible`, `text-overflow: clip`.
errors: none in console; visual contract violation only.
reproduction: Log in to the local app, seed a Post with a 104-char title and a `finalize` PublishEvent for the current workspace, open `/dashboard/observability`, inspect `.obs-outcome-main` computed styles.
started: Found during /gsd-verify-work 01 automated Playwright pass on 2026-11-29; recorded as UAT gap G-01-2, severity cosmetic.

## Eliminated

- hypothesis: Product code lacks truncation CSS on the title element.
  evidence: `.studio-page .obs-outcome-title` at studio.css:3414-3421 sets overflow:hidden, text-overflow:ellipsis, white-space:nowrap. The separate `.obs-outcome-main` rule (3407-3412) is a flex-column container, not the title.
  timestamp: 2026-11-30T00:00:00Z
- hypothesis: The title span has no `title` attribute carrying the full value (UAT artifact line 49).
  evidence: index.tsx:256-261 sets title={outcome.title ?? outcome.human_id ?? ''} on the `.obs-outcome-title` span. 01-UI-REVIEW.md:60 independently confirms title attributes on truncated id/title with human-id fallback.
  timestamp: 2026-11-30T00:00:00Z
- hypothesis: A later CSS rule overrides `.obs-outcome-title` truncation.
  evidence: Only one `.obs-outcome-title` rule exists; no `!important` or subsequent white-space/text-overflow override in the obs block.
  timestamp: 2026-11-30T00:00:00Z

## Evidence

- timestamp: 2026-11-30T00:00:00Z
  checked: resources/css/studio.css:3407-3421
  found: `.obs-outcome-main` = display:flex; flex-direction:column; gap:2px; min-width:0 (a container). `.obs-outcome-title` = font-size:14px; font-weight:600; overflow:hidden; text-overflow:ellipsis; white-space:nowrap.
  implication: Truncation is implemented on the title element; the flex container is correctly width-constrained (grid track minmax(0,1fr) + min-width:0), so the child has a definite width for ellipsis.
- timestamp: 2026-11-30T00:00:00Z
  checked: resources/js/pages/observability/index.tsx:254-266
  found: `<span className="obs-outcome-main">` wraps `<span className="obs-outcome-title" title={outcome.title ?? outcome.human_id ?? ''}>{...}</span>` plus a `.obs-outcome-meta` subline.
  implication: The UAT gap's claim that the title span "carries only the obs-outcome-main class; no truncate utility" contradicts the actual markup.
- timestamp: 2026-11-30T00:00:00Z
  checked: .planning/phases/01-publish-observability-monitoring/01-UAT.md:39-51 (G-01-2)
  found: Playwright measured `.obs-outcome-main` and reported white-space:normal / overflow:visible / text-overflow:clip — the browser's initial values for an element that sets none of those properties.
  implication: Fingerprint confirms the wrong element was measured. The real title element would report nowrap/hidden/ellipsis.
- timestamp: 2026-11-30T00:00:00Z
  checked: Height arithmetic against the DOM structure
  found: 41px ≈ one title line (~24px at the reported line-height) + 2px gap + meta subline (~15px at 12px). A white-space:nowrap element cannot wrap to two lines.
  implication: The "2 lines / 41px" reading is the container's title + meta children, not a wrapped title.
- timestamp: 2026-11-30T00:00:00Z
  checked: git blame on both rules/markup
  found: Truncation CSS and title attribute were introduced in commit 0c80b13 (2026-11-23), predating the 2026-11-29 UAT run.
  implication: The code under test already carried the long-text contract; no regression was introduced after UAT.
- timestamp: 2026-11-30T00:00:00Z
  checked: 01-UI-REVIEW.md:60 and 01-UI-SPEC.md:210,264,238
  found: Independent UI review confirms title attributes on truncated id/title; UI-SPEC long-text rule is satisfied by the existing implementation.
  implication: Corroborates that this is a verification defect, not a contract miss.

## Resolution

root_cause: "False-positive UAT check (test/verification defect), not a product bug. The automated Playwright assertion inspected `.obs-outcome-main` — a flex-column container that holds BOTH the title span and the `.obs-outcome-meta` subline — instead of the actual title element `.obs-outcome-title`. Because `.obs-outcome-main` intentionally sets no truncation properties, its computed styles were the browser defaults (white-space:normal, overflow:visible, text-overflow:clip), and its 41px height was the title line + 2px gap + meta line, misread as a 2-line wrapped title. The real title span (studio.css:3414-3421, index.tsx:254-266) already sets nowrap/hidden/ellipsis and a full-value `title` attribute, and has since commit 0c80b13 (2026-11-23), before the 2026-11-29 UAT run."
fix: "No source change required. Minimal correction: change the Playwright check to target `.obs-outcome-title` (expect white-space:nowrap, overflow:hidden, text-overflow:ellipsis, plus a `title` attribute), then close UAT gap G-01-2 as a false positive. Do NOT add truncation to `.obs-outcome-main` as the UAT artifact suggests — that element is the container (it also holds the meta subline) and applying ellipsis there would be wrong."
verification: "Static/source verification only (no dev server available): CSS rule, JSX markup, UAT artifact, git history and independent UI review all confirm the title element implements the contract; the reported measurements match the container's defaults and structure."
files_changed: [".planning/debug/obs-outcome-title-truncation.md"]
