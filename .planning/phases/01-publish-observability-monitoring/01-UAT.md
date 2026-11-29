---
status: complete
phase: 01-publish-observability-monitoring
source: [01-VERIFICATION.md]
started: 2026-11-29T10:30:00Z
updated: 2026-11-29T19:58:25.714Z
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
result: issue
reported: "Automated Playwright run verified: exact UI-SPEC copy and zero-state em dash; 75%/25% stacked bar and 3/1/2/1 counts; Succeeded/Failed semantic pills and human IDs; 60%-opacity partial reload on period switch (opacity 0.6 while is-reloading); dark-mode contrast (bg rgb(23,19,15), text rgb(244,235,221)); 4-across dashboard card grid (4 x 286.5px); forced HTTP 500 shows 'Could not load publish metrics.' + Retry, and Retry recovers. FAIL: one-line ellipsis truncation — a 104-char outcome title renders on 2 lines in `.obs-outcome-main` (white-space: normal, overflow: visible, text-overflow: clip), violating 01-UI-SPEC.md long-text rule."
severity: cosmetic

## Summary

total: 2
passed: 1
issues: 1
pending: 0
skipped: 0
blocked: 0

## Gaps

- gap_id: G-01-2
  truth: "Outcome-list titles truncate at one line with CSS ellipsis (01-UI-SPEC.md long-text rule)."
  status: failed
  reason: "Playwright measured a 104-char outcome title in `.obs-outcome-main` rendering at 2 lines (41px at 24px line-height) with white-space: normal, overflow: visible, text-overflow: clip."
  severity: cosmetic
  test: 2
  artifacts:
    - path: "resources/css/studio.css"
      issue: ".studio-page .obs-outcome-main does not set nowrap/overflow hidden/ellipsis."
    - path: "resources/js/pages/observability/index.tsx"
      issue: "Outcome title span carries only the obs-outcome-main class; no truncate utility."
  missing:
    - "Apply one-line truncation with CSS ellipsis to `.obs-outcome-main` and add a title attribute carrying the full value."
