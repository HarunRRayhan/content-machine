---
phase: 03-publish-progress-throughput
reviewed: 2026-12-04T21:46:37Z
depth: deep
files_reviewed: 34
files_reviewed_list:
  - app/Actions/Postsyncer/EnqueuePostPublishAction.php
  - app/Actions/Postsyncer/EnqueueVideoPublishAction.php
  - app/Actions/Postsyncer/PublishPostAction.php
  - app/Actions/Postsyncer/PublishVideoAction.php
  - app/Actions/Socialreins/PublishToSocialreinsAction.php
  - app/Data/Postsyncer/PublishGroupData.php
  - app/Jobs/PublishPostGroupJob.php
  - app/Jobs/PublishPostJob.php
  - app/Jobs/PublishSocialreinsJob.php
  - app/Jobs/PublishVideoGroupJob.php
  - app/Jobs/PublishVideoJob.php
  - app/Models/PublishGroup.php
  - app/Support/Postsyncer/PostsyncerClient.php
  - app/Support/Postsyncer/PublishState.php
  - app/Support/Postsyncer/PublishWaitException.php
  - app/Support/Socialreins/SocialreinsClient.php
  - app/Support/Socialreins/SocialreinsClientFactory.php
  - app/Support/Socialreins/SocialreinsException.php
  - database/migrations/2026_11_30_000001_create_publish_groups_table.php
  - tests/Concerns/PublishGroupConcurrencyFixture.php
  - tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php
  - tests/Feature/Socialreins/SocialreinsSplitPublishTest.php
  - tests/Unit/Actions/Postsyncer/PublishPostActionTest.php
  - tests/Unit/Actions/Postsyncer/PublishPostFanoutTest.php
  - tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php
  - tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php
  - tests/Unit/Jobs/PublishPostJobTest.php
  - tests/Unit/Jobs/PublishVideoJobTest.php
  - tests/Unit/Jobs/PublishWaitRereleaseTest.php
  - tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php
  - tests/Unit/Support/Postsyncer/PostsyncerClientInstrumentationTest.php
  - tests/Unit/Support/Postsyncer/PostsyncerClientTest.php
  - tests/Unit/Support/Postsyncer/PublishStateTableTest.php
  - tests/Unit/Support/Socialreins/SocialreinsClientBucketTest.php
findings:
  critical: 1
  warning: 2
  info: 2
  total: 5
  necessity: 0
status: issues_found
---

# Phase 03: Code Review Report

**Reviewed:** 2026-12-04T21:46:37Z
**Depth:** deep
**Files Reviewed:** 34
**Status:** issues_found

## Summary

Reviewed the 34 source/test PHP files in the Phase 03 branch diff against base `ddc146e`, tracing the publish path across enqueue → parent job → fan-out children → `PublishState` checkpoint rows → provider clients → aggregation. The split-publish carve-out (`fanOut: $split === null && ! is_array($progress['split'] ?? null)`) is present and intact on both enqueue actions; ordinary new publishes still opt into `fanOut: true`. The Phase 2 golden (`PublishPathGoldenTest.php`) and invariant (`PublishInvariantsTest.php`) suites, `ApplySocialreinsWebhookAction`, and both provider contracts are byte-unchanged. All `publish_groups` queries are workspace-scoped, no provider client sleeps, no new seam was added, and no credentials/tokens appear in event payloads (`recordProviderHttp()` emits only path/status/waited-seconds).

One **blocker** was found: the fan-out parent's final-state writer, `aggregate()`, has no production caller. The split carve-out rescued only split publishes; ordinary (non-split) new publishes — the common path — fan out, settle their child rows, and then strand in `running` with no public group, no `finalize(succeeded)` event, and no SocialReins handover, exactly the failure mode the debug doc diagnosed but fixed only for the split subset. Two warnings cover the unwired D-05 fail-closed row validator and missing child-failure propagation. The off-scope commit `56da1ed` sweep is recorded as INFO (already documented in `03-06-SUMMARY.md`).

## Critical Issues

### CR-01: Fan-out publishes are never finalized — `aggregate()` has no production caller (split carve-out masks only half the regression)

**File:** `app/Actions/Postsyncer/PublishPostAction.php:781`, `app/Actions/Postsyncer/PublishVideoAction.php:733`, `app/Jobs/PublishPostJob.php:267-281`, `app/Jobs/PublishVideoJob.php:169-185`, `app/Jobs/PublishPostGroupJob.php:89-111`, `app/Jobs/PublishVideoGroupJob.php:90-112`, `app/Actions/Postsyncer/EnqueuePostPublishAction.php:203`, `app/Actions/Postsyncer/EnqueueVideoPublishAction.php:140`

**Issue:** `PublishPostAction::aggregate()` and `PublishVideoAction::aggregate()` are defined as the sole writers of the final `publish_state` (D-17), but a full-repository call-site search (`grep aggregate(`) finds **no production caller**: the only invocations are in `PublishPostFanoutTest.php:161`, `PublishVideoFanoutTest.php:181`, and `PublishGroupFanoutConcurrencyTest.php:498/534/571/587/637/703`. The production chain is:

- `EnqueuePostPublishAction::dispatchJob()` (line 191-204) dispatches `PublishPostJob(fanOut: true)` for every non-split new publish; `EnqueueVideoPublishAction` (line 136-141) does the same for videos.
- `PublishPostJob::handle()` (line 267-281) calls `$action->fanOut(...)` and immediately `return`s. `PublishVideoJob::handle()` (line 169-185) does likewise.
- `fanOut()` (PublishPostAction.php:529-668, PublishVideoAction.php:471-622) claims, prepares, creates one `publish_groups` row per slot, dispatches one child per row, and returns. It never calls `finalizeSuccess()` or `aggregate()`.
- `PublishPostGroupJob::handle()` / `PublishVideoGroupJob::handle()` call only `handleGroup()`, which settles the child's own row via `completeGroupCheckpoint()` and never aggregates. Neither child has a completion callback, `failed()` handler, last-child counter, trigger, or observer.

Result: for every ordinary (non-split) new post/video publish, all children can settle their rows as `succeeded`, but no code path writes `publish_state = succeeded`, no `finalize(succeeded)` event is emitted, and no public group is written to the subject's `postsyncer` attribute — the item stays `running` permanently. This is the exact stranding the debug doc `.planning/debug/phase03-postmerge-regressions.md:10/16/20/64` identifies, but its `fanOut: false` carve-out protects **only split publishes**; the doc's blind-spot note (`:24`) assumed a "real parent trigger deferred to 03-05", and 03-05 (`.planning/phases/03-publish-progress-throughput/03-05-SUMMARY.md:138-146`, `03-04-SUMMARY.md:181-183`) strengthened `aggregate()` and added tests but explicitly introduced no trigger. The assumption was never realized. Split publishes are now fine; ordinary fan-out publishes are still broken in production. The fan-out tests invoke `aggregate()` synchronously in the test body, so a green suite masks this (see CR-01 fix note on test coverage).

**Fix:** Wire an idempotent parent continuation that calls `aggregate()` after children settle, keeping the parent as the sole final writer (D-17). For example, dispatch a dedicated `PublishPostAggregateJob` / `PublishVideoAggregateJob` from `fanOut()` that calls only `aggregate()` (delayed, `ShouldBeUnique` keyed by `subject:<id>:aggregate:<runToken>`), and re-dispatch the same deduplicated job from each child after `completeGroupCheckpoint()` returns true (the dedup key makes the last child's dispatch the effective one):

```php
// PublishPostAction::fanOut(), after the dispatch loop:
dispatch((new PublishPostAggregateJob($post, $runToken, $options))
    ->onConnection('postsyncer')->onQueue('postsyncer')
    ->delay(now()->addSeconds(30)));

// PublishPostAction::handleGroup(), after completeGroupCheckpoint(...) returns:
if (PublishState::completeGroupCheckpoint(...)) {
    dispatch((new PublishPostAggregateJob($post, $data->runToken, $options))
        ->onConnection('postsyncer')->onQueue('postsyncer'));
}
// PublishPostAggregateJob::handle() calls ONLY $action->aggregate(...);
// it must never call finalizeSuccess() directly (D-17).
```

Alternatively, keep the parent `PublishPostJob` alive with a bounded `release(30)` self-loop that skips `fanOut()` on subsequent attempts and calls `aggregate()` while any row is non-terminal. Add a queue-worker-level test that dispatches the enqueue job, runs the children, and asserts a `finalize(succeeded)` event/public group **without** calling `aggregate()` from test code.

## Warnings

### WR-01: D-05 fail-closed `publish_groups` row validation is dead in production

**File:** `app/Support/Postsyncer/PublishState.php:191-206`, `app/Support/Postsyncer/PublishState.php:529-546`, `app/Support/Postsyncer/PublishState.php:590-632`

**Issue:** `PublishState::assertGroupRowsForRun()` (the dedicated fail-closed validator for missing/partial/corrupt rows, which emits the correlated `invalid_progress` event) and the row-validation branch inside `saveProgressForRun()` (`$slot !== null && $sequence !== null && $provider !== null`, lines 191-206) are the implementation of locked decision D-05 and the D-07 payload-hash drift check. Neither is reachable from the live publish path:

- A full app-wide call-site search finds **zero** callers of `assertGroupRowsForRun()` (it is exercised only by `PublishStateTableTest.php`).
- Every one of the 11 production `saveProgressForRun()` calls (PublishState.php:826/877, PublishPostAction.php:387/422/455/503/612, PublishVideoAction.php:337/368/399/444/553) passes only `($subject, $progress, $runToken, $leaseId)` — the group arguments needed to enter the validation branch are never supplied.

`saveGroupCheckpoint()` (line 267-285) writes rows through `insertGroupRow()` directly with no validation, and `completeGroupCheckpoint()` selects by identity/tokens but not by allowed state or payload hash. Consequently a corrupt/partial row never triggers the D-05 "stop the run, leave publish_state untouched, record an event" behavior outside unit tests, and the D-07 hash-drift detection is inert. The fail-closed behavior that *is* live (`waitRowInvalid()` in `incrementPollAttempt`/`markCheckpointUncertain`) covers only the poll counter, not the checkpoint validation D-05 specifies.

**Fix:** Call the validator at every fan-out resume/child entry point before any checkpoint mutation, and route group-aware writes through the validated `saveProgressForRun()` path. For example, in `PublishState::prepareProgress()` immediately after `assertProgressShape()` and before the plan-hash check, when rows exist for this run:

```php
if (PublishState::latestSequence($subject, 0) !== null) {
    $this->assertGroupRowsForRun($subject, $existing, $jobId, $operationId, $runToken);
}
```

and, in `PublishPostAction::handleGroup()` / `PublishVideoAction::handleGroup()`, call `$state->assertGroupRowsForRun($post, $progress, $jobId, $data->operationId, $data->runToken)` before `publishPlannedGroup()`. Add a Feature test that corrupts a row and drives the real queue path to prove the run stops and one `invalid_progress` event is recorded.

### WR-02: Child-job failures are never recorded — no `failed()` handler and no terminal catch in `handleGroup()`

**File:** `app/Jobs/PublishPostGroupJob.php:89-111`, `app/Jobs/PublishVideoGroupJob.php:90-112`, `app/Actions/Postsyncer/PublishPostAction.php:695-768`, `app/Actions/Postsyncer/PublishVideoAction.php:648-720`

**Issue:** Both child jobs catch **only** `PublishWaitException`. `handleGroup()` in both actions likewise catches only `PublishWaitException`. Any other exception from the per-group body — a definitive provider 4xx, the `PostSyncer returned no media ids` guard (PublishPostAction.php:412-418), the `per-group publish plan no longer matches its child job` guard (lines 715-718 / 666-671), or a plan-reconciliation failure — escapes the child job. The child jobs have no `failed()` method, so Laravel exhausts 20 tries and drops the job without: (a) marking that group's `publish_groups` row `failed`, (b) writing `publish_error` on the subject, or (c) emitting a correlated terminal failure event. The parent job's `failed()` handler never runs because the *child* job is the one that failed. The subject remains `running` indefinitely with no operator-visible error, and once CR-01 is fixed `aggregate()` would see a permanently non-`succeeded` row and only emit a `not_succeeded` outcome event.

**Fix:** Give both child jobs a `failed()` handler that records only their own row under token checks, and add a bounded terminal catch in `handleGroup()`:

```php
// PublishPostGroupJob
public function failed(?Throwable $exception): void
{
    PublishState::failGroupCheckpoint(
        $this->post, $this->group->slot, $this->group->sequence,
        $this->group->provider, $this->group->runToken, $this->group->leaseToken,
        'group_failed:'.class_basename($exception),
    ); // token-checked, subject publish_state untouched (D-17/D-18)
}

// PublishPostAction::handleGroup() catch block
} catch (Throwable $e) {
    PublishState::failGroupCheckpoint(/* ... */);
    $this->recordWaitRetryEvent(...); // or a dedicated group_failed outcome event
    throw $e; // keep the worker retry/failed policy
}
```

Keep the row-scoped failure write inside `PublishState` so the parent remains the sole writer of the subject's final state (D-17) and D-18's no-`partial` rule holds.

## Info

### IN-01: Commit `56da1ed` swept unrelated pre-existing working-tree files (scope deviation)

**File:** `.planning/phases/03-publish-progress-throughput/03-06-SUMMARY.md:186-197`

**Issue:** Commit `56da1ed` included files outside Phase 03 plan scope: `.planning/config.json`, three `.planning/research/.cache/*.json` entries, `.planning/ui-reviews/.gitignore` plus dated console logs, eight `.playwright-mcp/*.yml` snapshots, and `composer.json` / `composer.lock` (a `sentry/sentry-laravel` constraint relaxation). These were pre-existing working-tree artifacts from an interrupted run, left byte-identical and documented in the summary — not a functional defect. Recorded here because the branch diff includes them and downstream scope consumers should not treat them as phase work. No action taken by this review (no source edits, no history rewrite).

**Fix:** No code change required. If branch hygiene matters before the Harun-gated merge, split those artifacts out with a scoped commit; otherwise leave as documented.

### IN-02: Stale class docblock on `PublishSocialreinsJob` contradicts its retry count

**File:** `app/Jobs/PublishSocialreinsJob.php:19-21` (vs. `:36`)

**Issue:** The class docblock still says "One try: the action itself resends frozen requests … so a queue retry would add nothing," while the property was changed to `public int $tries = 6` (line 36) with a `[30, 30, 30, 30, 30]` backoff for the bounded 429 fallback. The new inline comment at `:33-35` describes the new behavior, but the top-level docblock now misleads maintainers about the job's retry semantics.

**Fix:** Update the docblock to describe the webhook-first bounded fallback, e.g. replace "One try … would add nothing" with "Webhook-first settlement; a bounded missed-webhook fallback re-releases the same job up to 6 attempts with the provider delay."

---

_Reviewed: 2026-12-04T21:46:37Z_
_Reviewer: the agent (gsd-code-reviewer)_
_Depth: deep_
