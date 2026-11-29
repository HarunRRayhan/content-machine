---
status: testing
phase: 01-publish-observability-monitoring
source: [01-VERIFICATION.md]
started: 2026-11-29T10:30:00Z
updated: 2026-11-29T10:30:00Z
---

## Current Test

number: 1
name: Sentry end-to-end delivery (OBS-04)
expected: |
  A Sentry issue is delivered with the workspace and content/job/operation/run identifiers; see 01-USER-SETUP.md for the exact steps and the documented per-queue capture fallback.
awaiting: user response

## Tests

### 1. Sentry end-to-end delivery (OBS-04)
expected: Provision Sentry (org + Laravel project), set SENTRY_LARAVEL_DSN in Railway app env per ADR-0002, redeploy, run `php artisan sentry:test`, trigger a publish-path probe exception and one real publish, and confirm the issue carries workspace_id/publish_stage tags plus the publish context. A Sentry issue is delivered with the workspace and content/job/operation/run identifiers; see 01-USER-SETUP.md for the exact steps and the documented per-queue capture fallback.
result: [pending]

### 2. Rendered UI/interaction pass (UI-SPEC D7)
expected: Visual/interaction pass on /dashboard/observability and the dashboard home Publish health card — exact copy, 60%-opacity partial reload on period switch, stacked bar proportions, semantic pills, one-line ellipsis truncation, zero-attempt em dash, dark-mode contrast, and 4-across card flow. After the gap fix, forcing a 500 or network failure on a period switch must show the inline 'Could not load publish metrics.' alert with a working Retry control instead of a silent page.
result: [pending]

## Summary

total: 2
passed: 0
issues: 0
pending: 2
skipped: 0
blocked: 0

## Gaps
