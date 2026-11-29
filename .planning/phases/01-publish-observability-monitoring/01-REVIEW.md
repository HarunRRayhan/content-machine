---
phase: 01-publish-observability-monitoring
reviewed: 2026-11-29T08:27:41Z
depth: standard
files_reviewed: 29
files_reviewed_list:
  - app/Actions/Postsyncer/PublishPostAction.php
  - app/Actions/Postsyncer/PublishVideoAction.php
  - app/Actions/Socialreins/PublishToSocialreinsAction.php
  - app/Support/Observability/PublishEventRecorder.php
  - app/Data/Observability/PublishEventData.php
  - app/Support/Postsyncer/PostsyncerClient.php
  - app/Support/Socialreins/SocialreinsClient.php
  - app/Actions/Observability/BuildPublishObservabilityAction.php
  - app/Http/Requests/ObservabilityPeriodRequest.php
  - app/Http/Controllers/ObservabilityController.php
  - app/Console/Commands/PublishWatchdogCommand.php
  - app/Console/Commands/PrunePublishEventsCommand.php
  - app/Actions/Observability/SendPublishWatchdogAlertAction.php
  - config/observability.php
  - config/logging.php
  - config/sentry.php
  - routes/console.php
  - app/Contracts/PublishErrorContext.php
  - app/Support/Observability/SentryPublishErrorContext.php
  - app/Providers/AppServiceProvider.php
  - bootstrap/app.php
  - app/Models/PublishEvent.php
  - database/migrations/2026_11_22_000001_create_publish_events_table.php
  - app/Jobs/PublishPostJob.php
  - app/Jobs/PublishSocialreinsJob.php
  - app/Http/Controllers/DashboardController.php
  - resources/js/pages/observability/index.tsx
  - resources/js/pages/dashboard/home.tsx
  - resources/js/components/app-sidebar.tsx
findings:
  critical: 0
  warning: 3
  info: 1
  total: 4
  necessity: 0
status: issues_found
---

# Phase 01: Code Review Report

**Reviewed:** 2026-11-29T08:27:41Z
**Depth:** standard
**Files Reviewed:** 29
**Status:** issues_found

## Summary

Reviewed the phase's production source scope (publish-path instrumentation, the publish-event DTO/recorder/model/migration, provider clients, watchdog and prune commands, Sentry seam, and the observability read path and React pages). Findings were verified against the actual source and, for the frontend finding, against the installed Inertia core dispatch code. No Critical issue or publish-behaviour regression was found. Three Warning-level defects affect the new observability guarantees (error-state reachability, watchdog alert reliability, and terminal-event completeness for retry exhaustion); one Info-level robustness note concerns the recorder's stated swallow contract. Review is advisory; no source files were modified.

## Warnings

### WR-01: Observability error alert is unreachable for aggregate load failures

**File:** `resources/js/pages/observability/index.tsx:93-110` (alert render at `145-163`)

**Issue:** The period switch attaches only `onError` to `router.get()`. Inertia core calls `onError` only when the response page props contain a non-empty `errors` bag (`node_modules/@inertiajs/core/dist/index.js:2923-2928`). HTTP 4xx/5xx responses go to `onHttpException` (`:2899-2909`, `:2972-2977`) and network failures to `onNetworkError`; neither calls `onError`. This page's read path has no validation props, so the documented error state ("Could not load publish metrics." plus Retry, UI-SPEC E1-E8) can never be reached for the failure it was built for. Users get Inertia's generic HTTP dialog instead of the specified inline alert.

**Fix:** Wire all failure channels to the same state setter, e.g. add `onHttpException: () => { setReloading(false); setLoadFailed(true); return false; }` and `onNetworkError: () => { setReloading(false); setLoadFailed(true); }` alongside the existing `onError` callback (returning `false` from `onHttpException` suppresses the generic dialog).

### WR-02: Watchdog consumes its daily dedup key before confirming an alert recipient

**File:** `app/Console/Commands/PublishWatchdogCommand.php:285-311`

**Issue:** `alertFor()` performs `Cache::add($key, ...)` (line 299) before resolving `$workspace`/`$owner` (lines 303-307). When a stuck/failed item has no workspace or team owner yet, the first detection of the day claims the dedup key and then returns without alerting. Once an owner is attached, subsequent same-day runs are suppressed by both the cache key and the outbox `logical_key`, so the condition goes unreported for the rest of the day.

**Fix:** Resolve the workspace and owner first and return early if either is missing; only then call `Cache::add()` and dispatch `$alertAction->handle(...)`.

### WR-03: Retry-exhausted post publishes emit no `finalize(failed)` event

**File:** `app/Actions/Postsyncer/PublishPostAction.php:365-419`, `app/Jobs/PublishPostJob.php:102-189`

**Issue:** For a repeatable failure with a known outcome, `recordFailureForRun()` sets `publish_state = failed` (line 3505), returns `false`, and the catch block records a `retry` event then rethrows (lines 386-388) without recording `finalize(failed)`. The job's `failed()` hook records no publish event either. A run that exhausts `tries` therefore ends with retry events but no terminal finalize event. `BuildPublishObservabilityAction::handle()` counts attempts only from finalize events (`app/Actions/Observability/BuildPublishObservabilityAction.php:96-108`), so these permanently failed publishes are absent from the success-rate denominator, and `PublishWatchdogCommand::exhaustedPublishes()` (`app/Console/Commands/PublishWatchdogCommand.php:182-190`) cannot alert on them.

**Fix:** In `PublishPostJob::failed()`, after its transaction commits and only when the run is still owned and truly terminal (no further retry will be dispatched), record `PublishEventData::finalize(... outcome: 'failed')` with the job's operation/run/job ids; or carry a terminal-attempt flag into the action so its catch records the failed twin on the last attempt.

## Info

### IN-01: Log emission sits outside the recorder's documented swallow discipline

**File:** `app/Support/Observability/PublishEventRecorder.php:41-65`

**Issue:** The class docblock promises "a database failure can never propagate to the caller — observability must never break, roll back, or fail a publish" (lines 23-25), but `Log::channel('publish')->info()` at line 43 is not wrapped; only the context attach (50-54) and DB write (56-65) are. A throw from the log handler would escape into the publish path, contradicting D-07. Current config uses a stderr `StreamHandler`, so this is unlikely in practice; the D-07 tests force DB failure only.

**Fix:** Wrap the log call in its own `try { ... } catch (Throwable) { }` (log-first ordering is preserved) or document explicitly that the log channel is exempt from the swallow guarantee.

---

_Reviewed: 2026-11-29T08:27:41Z_
_Reviewer: the agent (gsd-code-reviewer), executed inline — no subagent tool available in this runtime_
_Depth: standard_
