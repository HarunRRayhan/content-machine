---
status: complete
phase: 01-publish-observability-monitoring
source: [01-VERIFICATION.md]
started: 2026-11-29T10:30:00Z
updated: 2026-11-29T20:01:45.144Z
---

## Current Test

[testing complete]

## Tests

### 1. Sentry end-to-end delivery (OBS-04)
expected: Provision Sentry (org + Laravel project), set SENTRY_LARAVEL_DSN in Railway app env per ADR-0002, redeploy, run `php artisan sentry:test`, trigger a publish-path probe exception and one real publish, and confirm the issue carries workspace_id/publish_stage tags plus the publish context. A Sentry issue is delivered with the workspace and content/job/operation/run identifiers; see 01-USER-SETUP.md for the exact steps and the documented per-queue capture fallback.
result: pass
user_confirmation: "CONFIRMED in Sentry UI (local env, event e4e0bae9): issue 'UAT-PUBLISH-CONTEXT-PROBE-20261130' carries tags workspace_id=8 and publish_stage=finalize, and Contexts > publish contains content_id=11, content_type=App\\Models\\Post, job_id=job-uat, operation_id=op-uat, run_token=[Filtered by Sentry PII setting], workspace_id=8. sentry:test issue also confirmed with 2 events."
local_probe: "PASS — SDK 4.31.0 delivered a captured exception to a local Sentry-compatible sink with DSN set inline; envelope contained tags workspace_id=8, publish_stage=finalize and publish context {workspace_id:8, content_id:11, content_type:App\\Models\\Post, job_id:job-uat, operation_id:op-uat, run_token:run-uat}."
user_cli_probe: "PASS — user ran plain `php artisan sentry:test` from the local dev machine with the real DSN configured; output: 'DSN discovered from Laravel config or `.env` file! Sending test event.. Test event sent with ID: 7ddc61c81c0d4da0a9125da86b4f4f43'. Publish-path probe exception and publish-context probe were also sent (event IDs 67d2fbf67a3d4213800a2d65afdca3eb for context probe). Awaiting confirmation of the issue in the Sentry UI."

### 2. Rendered UI/interaction pass (UI-SPEC D7)
expected: Visual/interaction pass on /dashboard/observability and the dashboard home Publish health card — exact copy, 60%-opacity partial reload on period switch, stacked bar proportions, semantic pills, one-line ellipsis truncation, zero-attempt em dash, dark-mode contrast, and 4-across card flow. After the gap fix, forcing a 500 or network failure on a period switch must show the inline 'Could not load publish metrics.' alert with a working Retry control instead of a silent page.
result: pass
source: automated
reported: "Automated Playwright run verified: exact UI-SPEC copy and zero-state em dash; 75%/25% stacked bar and 3/1/2/1 counts; Succeeded/Failed semantic pills and human IDs; 60%-opacity partial reload on period switch (opacity 0.6 while is-reloading); dark-mode contrast (bg rgb(23,19,15), text rgb(244,235,221)); 4-across dashboard card grid (4 x 286.5px); forced HTTP 500 shows 'Could not load publish metrics.' + Retry, and Retry recovers. Initial truncation finding was a FALSE POSITIVE from measuring the wrong element (`.obs-outcome-main`, a flex container holding title + meta line). Diagnosed via `.planning/debug/obs-outcome-title-truncation.md`: the actual title element `.obs-outcome-title` already has `overflow: hidden; text-overflow: ellipsis; white-space: nowrap` (studio.css:3414-3421) and a full-value `title` attribute (index.tsx:255-266). No source change needed."

## Summary

total: 2
passed: 2
issues: 0
pending: 0
skipped: 0
blocked: 0

## Gaps

- gap_id: G-01-2
  truth: "Outcome-list titles truncate at one line with CSS ellipsis (01-UI-SPEC.md long-text rule)."
  status: resolved_false_positive
  reason: "Original Playwright assertion measured `.obs-outcome-main`, a flex column container holding both the title and the meta subline, not the title element. The real `.obs-outcome-title` already sets nowrap/overflow hidden/ellipsis plus a full-value title attribute; no product defect exists."
  severity: cosmetic
  test: 2
  resolved_by: ".planning/debug/obs-outcome-title-truncation.md (commit 6f9c56e)"
  resolved_at: 2026-11-30
  artifacts:
    - path: "resources/css/studio.css"
      issue: "Resolved: .studio-page .obs-outcome-title (line 3414) already sets the truncation rule; .obs-outcome-main is intentionally a column container for title + meta."
    - path: "resources/js/pages/observability/index.tsx"
      issue: "Resolved: the title span carries .obs-outcome-title and a title attribute with the full value (lines 255-266)."
  missing: []
