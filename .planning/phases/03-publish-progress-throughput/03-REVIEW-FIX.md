---
phase: 03-publish-progress-throughput
fixed_at: 2026-12-07T09:02:00Z
review_path: .planning/phases/03-publish-progress-throughput/03-REVIEW.md
iteration: 1
findings_in_scope: 3
fixed: 4
skipped: 1
status: all_fixed
---

# Phase 03: Code Review Fix Report

**Fixed at:** 2026-12-07T09:02:00Z
**Source review:** `.planning/phases/03-publish-progress-throughput/03-REVIEW.md`
**Iteration:** 1
**Branch:** `gsd/phase-03-publish-progress-throughput` (root `D:/Devsroom-Work/content-machine`, verified before every edit and commit; no push, no merge, `main` untouched)

**Summary:**
- Findings in scope: 3 (CR-01, WR-01, WR-02)
- Fixed: 4 (3 in-scope + the explicitly permitted trivial IN-02 docblock)
- Skipped: 1 (IN-01, documented scope sweep)

## Fixed Issues

### CR-01: Fan-out publishes are never finalized - `aggregate()` has no production caller

**Files modified:** `app/Support/Postsyncer/PublishState.php`, `app/Actions/Postsyncer/PublishPostAction.php`, `app/Actions/Postsyncer/PublishVideoAction.php`, `app/Jobs/PublishPostAggregateJob.php`, `app/Jobs/PublishVideoAggregateJob.php`
**Commit:** `6a8b964`
**Applied fix:** Completed the interrupted `PublishPostAggregateJob` / `PublishVideoAggregateJob` work and gave both a production trigger:

- `PublishState::allGroupRowsSettled()` implemented against workspace-scoped `publish_groups` rows for the run token. A planned slot is settled only when its latest row is terminal (`succeeded` / `failed` / `uncertain`); a missing, foreign or corrupt row is never settled, and a `succeeded` row must still carry the planned index + group key in its request payload.
- The existing planned-group predicate moved to `PublishState::allPlannedGroupsCompleted()` (one source of truth) and both actions delegate to it, so the aggregate gate and the final writer share the same semantics.
- `fanOut()` dispatches the delayed aggregate continuation after the children; each child that actually settles its row (`completeGroupCheckpoint()` returned true) re-dispatches it. `ShouldBeUnique` (subject + run token) collapses the parent dispatch and every child poke into one effective aggregate.
- The aggregate continuation only calls `aggregate()` (never `finalizeSuccess()` directly), so the parent remains the sole final-state writer (D-17). It waits for every planned row, re-releases itself while rows are unsettled, no-ops when the run already finalized, and never writes a `partial` state (D-18).
- The blocked-sibling `not_succeeded` outcome event is de-duplicated per run, because the continuation can legitimately be delivered more than once.

### WR-01: D-05 fail-closed `publish_groups` row validation is dead in production

**Files modified:** `app/Support/Postsyncer/PublishState.php`, `app/Actions/Postsyncer/PublishPostAction.php`, `app/Actions/Postsyncer/PublishVideoAction.php`
**Commit:** `6a8b964`
**Applied fix:** `assertGroupRowsForRun()` is now called where rows are read for resume/hand-off:

- `PublishState::prepareProgress()` validates the run's rows on a resumed run (only when rows for that run already exist, so a legacy in-flight JSON-only publish per D-04 is untouched).
- `PublishPostAction::handleGroup()` / `PublishVideoAction::handleGroup()` validate before handing a group to the provider.

Both call sites catch the validator's `PostsyncerException`: the validator has already recorded exactly one correlated `invalid_progress` event, and the run stops without touching `publish_state` (no self-heal, no state flip). `assertGroupRowsForRun()` gained an optional `$requirePayloadHash` argument (default `true`, so existing callers/tests are unchanged). Production passes `false` because a row's hash is that group's own in-flight payload, while the JSON mirror is a different snapshot - comparing them would fail every resumed run; the structural checks (row present, provider, state, phase) are the fail-closed D-05 guarantee that is now live.

### WR-02: Child-job failures are never recorded

**Files modified:** `app/Jobs/PublishPostGroupJob.php`, `app/Jobs/PublishVideoGroupJob.php`, `app/Support/Postsyncer/PublishState.php`
**Commit:** `6a8b964`
**Applied fix:** Added `PublishState::failGroupCheckpoint()` - the same locked, workspace-scoped identity + `hash_equals` token fence as `completeGroupCheckpoint()` (shared through `lockedGroupRow()` / `rowTokensMatch()`), which never overwrites a `succeeded` row and never touches the subject's `publish_state`. Both child jobs now have a `failed()` handler that marks only their own row (`group_failed:{Exception}`) and emits one correlated `outcome` event (`group_failed`, slot, reason) through `PublishEventRecorder`, carrying the job id, operation id, run token and group key. Nothing auto-reconciles.

### IN-02 (trivial, explicitly permitted): stale `PublishSocialreinsJob` docblock

**Files modified:** `app/Jobs/PublishSocialreinsJob.php`
**Commit:** `5f6c906`
**Applied fix:** Replaced the "One try ... a queue retry would add nothing" docblock with the actual webhook-first + bounded 6-attempt missed-webhook fallback description. Documentation only.

## Skipped Issues

### IN-01: Commit `56da1ed` swept unrelated pre-existing working-tree files

**File:** `.planning/phases/03-publish-progress-throughput/03-06-SUMMARY.md:186-197`
**Reason:** out of scope for this pass (documented scope sweep, no functional defect)
**Original issue:** Pre-existing working-tree artifacts (planning caches, UI review logs, Playwright snapshots, composer constraints) were included byte-identical in a phase commit. The review itself records no action taken and recommends a scoped commit only if branch hygiene matters before the Harun-gated merge. Left as documented; no history rewrite was performed.

---

## Verification

**Where:** main checkout, branch `gsd/phase-03-publish-progress-throughput` (the pinned root/branch given for this continuation; no isolated worktree was created because the in-progress files were uncommitted in the main checkout).

- New/updated targeted tests: 20 passed (148 assertions) across `PublishAggregateContinuationTest`, `PublishPostFanoutTest`, `PublishVideoFanoutTest`.
- Publish-path targeted suites: 208 tests, 208 passed (1515 assertions) - fan-out, concurrency, `PublishState` table/unit, post/video action + job tests, golden and invariant suites, split-publish post/video suites.
- Full suite (`php -d memory_limit=1G vendor/bin/pest`): **1753 tests, 1750 passed, 0 failures, 3 errors** - exactly the known pre-existing Windows-only errors (2 × `symlink(): Permission denied`, 1 × `proc_open(/dev/null)`).
- `./vendor/bin/pint --test`: exit 0.
- `./vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 7): 0 errors.
- `PublishPathGoldenTest` and `PublishInvariantsTest`: byte-unchanged (not modified) and green.

---

_Fixed: 2026-12-07T09:02:00Z_
_Fixer: the agent (gsd-code-fixer)_
_Iteration: 1_
