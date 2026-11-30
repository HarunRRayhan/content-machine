---
phase: 02-publish-path-decomposition
reviewed: 2026-11-30T10:47:27Z
depth: deep
files_reviewed: 21
files_reviewed_list:
  - app/Actions/Postsyncer/PublishPostAction.php
  - app/Actions/Postsyncer/PublishVideoAction.php
  - app/Actions/Postsyncer/SyncScheduledPostsAction.php
  - app/Actions/Socialreins/PublishToSocialreinsAction.php
  - app/Contracts/PostsyncerClientContract.php
  - app/Contracts/SocialreinsClientContract.php
  - app/Providers/AppServiceProvider.php
  - app/Support/Postsyncer/MediaResolution.php
  - app/Support/Postsyncer/PlanReconciler.php
  - app/Support/Postsyncer/PostsyncerClient.php
  - app/Support/Postsyncer/PostsyncerClientFactory.php
  - app/Support/Postsyncer/PublishState.php
  - app/Support/Socialreins/SocialreinsClient.php
  - app/Support/Socialreins/SocialreinsClientFactory.php
  - tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php
  - tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php
  - tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php
  - tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php
  - tests/Unit/Support/Postsyncer/MediaResolutionTest.php
  - tests/Unit/Support/Postsyncer/ProviderClientContractTest.php
  - tests/Unit/Support/Postsyncer/PublishStateTest.php
findings:
  critical: 0
  warning: 1
  info: 2
  total: 3
  necessity: 0
status: issues_found
---

# Phase 2: Code Review Report

**Reviewed:** 2026-11-30T10:47:27Z
**Depth:** deep
**Files Reviewed:** 21
**Status:** issues_found

## Summary

Reviewed the full Phase 2 decomposition diff (`ea82b7d..0084805`, 21 source files) against the pre-extraction monolith, tracing every changed hunk in `PublishPostAction` and `PublishVideoAction`, the three new collaborators (`PublishState`, `PlanReconciler`, `MediaResolution`), the two contracts/factories, and the invariant/golden suites.

The publish-path invariants requested for this review largely hold and I could not prove a behavior regression:

- **Behavior preservation:** every changed hunk is a delegation or a `PostsyncerClientContract::forConfig` / `SocialreinsClientContract::forLanguage` derivation with identical config, rate-limit budget (handle = 120s, reconciliation = 0s), recorder, and workspace id. Progress key order, verbatim fail-closed messages, and canonical hashing bodies (`canonicalValue`/`canonicalJson`/`groupKey`/`stableMediaUrl`/`planMetadata`) are byte-identical to the monolith.
- **Duplicate-delivery guard:** `PublishState::alreadySucceeded()` (`PublishState.php:70-74`) is the same `publish_state === 'succeeded' && hasExistingPublicGroup()` check as the two old private methods; invariant tests assert `Http::assertNothingSent()` for post/video with populated, absent, and empty groups.
- **Fail-closed hash single ownership:** `Retry requires a new publish plan.` appears in exactly one production location — `PlanReconciler.php:65`. `PublishState.php` contains only one `plan_hash` reference (`PublishState.php:330`, a shape write) and zero comparisons; both Actions' `assertPlanUnchanged` wrappers are gone.
- **Video/lease asymmetry:** `PublishVideoAction.php` has zero `publish_lease_id` / `publish_claimed_at` / `leaseId` references; `PublishState::saveProgressForRun`'s video branch writes only `publish_progress`, and `assertPlanUnchanged` is called with `leaseId = null` for video.
- **Recorder ordering:** `PublishState`'s only `recorder->record` is `recordCheckpointEvent()` (`PublishState.php:186-212`), called from the Actions after `saveProgressForRun()`'s `DB::transaction` returns; finalize/retry events remain outside transactions.
- **Contract bindings worker safety:** both `AppServiceProvider` bindings are plain `bind()` lines (`AppServiceProvider.php:53-54`); neither factory constructor resolves `CurrentWorkspace`, and all 10 injection sites derive a client via `forConfig`/`forLanguage`.
- **Direct-construction compatibility:** every new constructor parameter has a stateless concrete default (`new PostsyncerClientFactory`, `new SocialreinsClientFactory`), so existing `new Action(...)` call sites and container resolution both work.

Findings below are one SOLID/LSP warning in the injected factory shells and two dead-code/quality items. No blocker was provable from the repository.

## Narrative Findings (AI reviewer)

## Warnings

### WR-01: Factory shells are substitutable-by-type but not by behavior (LSP violation)

**File:** `app/Support/Postsyncer/PostsyncerClientFactory.php:16-40`, `app/Support/Socialreins/SocialreinsClientFactory.php:19-36`
**Issue:** Both factories implement the *full* narrow contracts while being constructed with blank, non-functional config — `PostsyncerConfig::fromArray([])` with no API key (`PostsyncerClientFactory.php:21`) and `SocialreinsConfig::fromWorkspace(new Workspace)` plus an empty-language string (`SocialreinsClientFactory.php:21-22`). They inherit every provider method (`uploadFromUrls`, `createPost`, `getPost`, `getPostWithAccountDetails`, `listAccounts`, `createGroup`, `retryGroup`) and will execute those methods against an unconfigured provider if any caller uses the injected contract instance directly. The phase's solution states this explicitly ("provider calls must go through `forConfig()`/`forLanguage()`" — `02-02-SUMMARY.md:49-51`), but nothing in the type system enforces it: a new call site is free to do `$this->postsyncerClient->listAccounts(...)` and get a silent no-auth/bad-token request rather than a clear error. That is a Liskov substitution violation of CLAUDE.md §3 (a `PostsyncerClientContract` must be swappable with no caller-side changes). Today it is avoided only by convention: grep confirms all 10 injection sites derive first (`PublishPostAction.php:144,557,764,1379,1544,1890`, `PublishVideoAction.php:113,478,916`, `SyncScheduledPostsAction.php:84`, `PublishToSocialreinsAction.php:460,545`). The risk is latent but real for the next consumer.
**Fix:** Split the seam so the injected interface only declares the derivation method (`forConfig` / `forLanguage`), and return a separate `PostsyncerClientContract` / `SocialreinsClientContract` from it for provider calls. If that is too large a refactor for this phase, make the inherited provider methods fail loudly on the shell, e.g. override `listAccounts()`/`createPost()`/`createGroup()` in each factory to `throw new LogicException('Use forConfig()/forLanguage() to derive a client before provider calls.')`, converting a silent bad request into an immediate, obvious error.

## Info

### IN-01: `MediaResolution`'s instance surface has no production call site

**File:** `app/Support/Postsyncer/MediaResolution.php:23-54`
**Issue:** The collaborator introduces a constructor-injected `MediaUrlResolver` plus `forPost()`, `forVideo()`, and `publishingAt()` wrapper methods. No production code constructs `MediaResolution` or calls any of them — the planners use `MediaUrlResolver` directly (`PostPublishPlanner.php:31,117-118`, `VideoPublishPlanner.php:65`), and both publish Actions use only the static `MediaResolution::canonicalUrls()` (`PublishPostAction.php:1071,1167,1690,1738,3351,3673`; `PublishVideoAction.php:693,814,1856`). The only `new MediaResolution(...)` in the repository is in its own test (`tests/Unit/Support/Postsyncer/MediaResolutionTest.php:32`). The instance methods are dead code; the class is effectively a static helper namespace for one method.
**Fix:** Reduce `MediaResolution` to the static `canonicalUrls()` helper and delete the constructor and three instance wrappers (and their test cases), or, if the intent was genuinely to route media resolution through this collaborator, inject it into `PostPublishPlanner`/`VideoPublishPlanner` and replace their direct `MediaUrlResolver` calls. Pick one so there is a single live home for URL resolution.

### IN-02: `PublishState` constructed three times per run, twice only to reach a static method

**File:** `app/Actions/Postsyncer/PublishPostAction.php:93-98,160,3234-3249`, `app/Actions/Postsyncer/PublishVideoAction.php:47-52,1712-1723`
**Issue:** `PublishState::alreadySucceeded()` is `static` and reads only subject attributes (`PublishState.php:70-91`), yet each `handle()` builds a throwaway `PublishState` (including a lazy `$post->workspace` relationship load and a `PostsyncerConfig::fromWorkspace(...)` derivation) solely to call it. The instance is then replaced after claim (`PublishPostAction.php:137`, `PublishVideoAction.php:108`), and `prepareProgress()` / `recordFailureForRun()` each construct yet another instance (`PublishPostAction.php:3295`, `3234-3239`). This is harmless but adds work and obscures where state actually lives; the pre-extraction guard was a pure two-line check with no config dependency.
**Fix:** Call `PublishState::alreadySucceeded($post)` statically at the top of `handle()` and keep only one instance (built after claim) for the state-changing operations. `recordFailureForRun()` can reuse that instance if a single `$state` is threaded through the method, or remain a static-style helper if it needs no config (it currently does not read `$this->config`/`$this->workspace` at all).

---

_Reviewed: 2026-11-30T10:47:27Z_
_Reviewer: the agent (gsd-code-reviewer)_
_Depth: deep_
