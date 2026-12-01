---
status: awaiting_human_verify
trigger: "Diagnose and fix the post-merge regressions found after Phase 03 waves 1–3 on feature branch gsd/phase-03-publish-progress-throughput. Commit the fix atomically. Do NOT push, merge, or touch main."
created: 2026-12-02T00:00:00Z
updated: 2026-12-02T00:00:00Z
---

## Current Focus

hypothesis: H1 — the 10 split-path failures (running states, zero PS API calls, take_down message) are caused by 03-04's `EnqueuePostPublishAction::dispatchJob()` opting every NEW enqueue into `fanOut: true`, while `SocialreinsSplitPublishTest::runQueued()` only drives PublishPostJob/PublishSocialreinsJob and never the `PublishPostGroupJob` children nor the parent `aggregate()` (D-17). The 03-06 tries assertion is a separate stale test. The evidence' bounded-wait root-cause guess is NOT the mechanism: no wait is thrown; PS work is simply never executed.
test: Falsification experiment — temporarily flip `fanOut: true` -> `false` in EnqueuePostPublishAction::dispatchJob() and run SocialreinsSplitPublishTest; H1 predicts all 10 split failures disappear.
expecting: Confirmed — all 25 split tests pass with fanOut=false; choosing narrow split-only carve-out (b).
next_action: "Apply the split-only fanOut carve-out in EnqueuePostPublishAction::dispatchJob(), update the stale tries assertion, add a regression assertion, then verify."
bug_class: Bohrbug (deterministic assertion mismatches after commits 03-04/03-06)
reasoning_checkpoint:
  hypothesis: "03-04's EnqueuePostPublishAction::dispatchJob() sets fanOut:true for every new enqueue; split publishes depend on PublishPostAction::handle()'s synchronous finalizeSuccess to call ContinueSplitOnSocialreinsAction, but fanOut() only dispatches children and the parent aggregate() trigger is deferred to 03-05. Split runs therefore stay `running`, never call the PS API in the test worker, and never hand over to SocialReins."
  confirming_evidence:
    - "Reverting only `fanOut: true` -> `false` made all 25 SocialreinsSplitPublishTest cases pass (25/25, 140 assertions)."
    - "Baseline reproduction: 11 failures + 1 error, all split symptoms (running instead of failed/queued, 0 PS requests, handover message) with unchanged bounded-wait code."
    - "PublishPostAction::fanOut() (529-668) dispatches children but never calls aggregate(); only handle() -> finalizeSuccess() -> ContinueSplitOnSocialreinsAction hands over, and 03-04-SUMMARY:183 says the parent trigger is intentionally deferred to 03-05."
    - "SocialreinsSplitPublishTest::runQueued() (140-156) has no branch for PublishPostGroupJob; those children are queued but never executed."
  falsification_test: "If split enqueues with fanOut:false still produce `running`/missing-API results, the mechanism is wrong; global fanOut:false already disproved that. If ordinary (non-split) enqueues also stop fanning out, the carve-out would be too broad — guarded by the existing test_new_enqueue_dispatches_fanout_job."
  fix_rationale: "Keep split runs on the legacy synchronous path that actually finalizes the PostSyncer half before the SocialReins handover; leave ordinary new enqueues on fan-out. This addresses the missing finalization trigger directly, without adding a `partial` state, automatic reconciliation at the cap, webhook-precedence changes, or 03-05's concurrency scope."
  blind_spots: "Production workers have a real parent trigger deferred to 03-05; until then real split publishes on fan-out would strand, which this carve-out avoids for split runs. Non-split fan-out finalization is unchanged but also untriggered until 03-05 (pre-existing 03-04 limitation, out of scope)."
  candidate_causes:
    - "code: 03-04 fanOut opt-in split publishes away from the only path that finalizes and hands over (CONFIRMED)."
    - "config/test: the legacy test worker helper does not run PublishPostGroupJob children or parent aggregate() — amplifier that exposes the missing production trigger, not an independent root cause."
    - "data: legacy serialized jobs default to fanOut=false and pass (experiment + PublishPostFanoutTest::test_legacy_job_payload_keeps_the_synchronous_path), proving the path difference is causal."
  and_gate: "No — a single cause (split runs moved to fan-out before the parent trigger exists) explains all 10 split failures; the video tries assertion is an independent stale test from 03-06."

## Symptoms

expected: Full suite green after Phase 03 waves 1-3 (1731 tests); golden + invariant suites unchanged and green.
actual: 1715 passed, 12 failures + 4 errors. 12 failures/errors: 3 known Windows symlink/proc_open errors (must not fix), 1 timestamp flake, 1 PublishVideoJobTest tries mismatch (20 vs 3), 9 SocialreinsSplitPublishTest state mismatches (running vs failed/queued), 1 SocialreinsSplitPublishTest line 184 Undefined array key 0, 1 take_down message mismatch.
errors: "PublishVideoJobTest: expected tries 3, actual 20"; "SocialreinsSplitPublishTest expects failed/queued but gets running (lines 213,241,498,550,573,595,607,638,686)"; "take_down_reports_a_published_postsyncer_half expects PostSyncer message, gets handover-in-progress"; "line 184: Undefined array key 0"; "PostsyncerOffTest updated_at 1 second mismatch"; pre-existing Windows: "symlink(): Permission denied", "proc_open(/dev/null)".
reproduction: Run full Pest suite on dedicated PostgreSQL test DB (gsd-testing-pg, postgres:17, database testing, port 5544).
started: After Phase 03 waves 1-3 merged into gsd/phase-03-publish-progress-throughput.

## Eliminated

(none yet)

## Evidence

- timestamp: 2026-12-02T00:00:00Z
  checked: git rev-parse / branch / status
  found: Root D:/Devsroom-Work/content-machine, branch gsd/phase-03-publish-progress-throughput, clean tree.
  implication: Safe to proceed with edits and atomic commit on the correct branch.
- timestamp: 2026-12-02T00:00:00Z
  checked: 03-CONTEXT.md D-08..D-11, D-16..D-18; 03-03/03-06 summaries
  found: Cap=12 polls, 13th leaves publish_state untouched and routes to operator; both jobs deliberately have tries=20 with unused [10,60,300] backoff; 03-04 fans out new enqueues; child jobs never finalize, parent aggregate() is sole final writer (03-05 will wire the parent trigger).
  implication: The tries=3 assertion is definitively stale; bounded wait does not flip publish_state, so it cannot explain `running` results.
- timestamp: 2026-12-02T00:00:00Z
  checked: pest SocialreinsSplitPublishTest.php + PublishVideoJobTest.php (reproduction)
  found: 32 tests, 20 passed, 11 failed + 1 error. 10 split tests see `running` (or 0 HTTP calls) instead of failed/queued; take_down sees 'The SocialReins half is still being handed over...'; video job tries assertion 20 vs 3; line 184 Undefined array key 0 because no PS create request was recorded.
  implication: Deterministic, one common mechanism for the 10 split failures, separate stale assertion for the video job.
- timestamp: 2026-12-02T00:00:00Z
  checked: tests/Feature/Socialreins/SocialreinsSplitPublishTest.php::runQueued() (140-156)
  found: match handles only PublishPostJob and PublishSocialreinsJob; PublishPostGroupJob falls to `default => null`.
  implication: With 03-04 fanOut opt-in, PS child jobs are queued but never run, so no PS HTTP call happens and finalization never occurs.

## Resolution

root_cause: "03-04 made EnqueuePostPublishAction::dispatchJob() opt every new enqueue into PublishPostJob(fanOut: true), but split publishes only hand over to SocialReins through PublishPostAction::handle() -> finalizeSuccess() -> ContinueSplitOnSocialreinsAction. fanOut() dispatches per-group children and never calls aggregate(); the parent trigger is deliberately deferred to 03-05 (03-04-SUMMARY:183). Split runs therefore stayed `running`, never wrote a PostSyncer group in the worker-used path, never handed over, and the legacy split tests saw running instead of failed/queued plus the handover-in-progress take-down message. `Undefined array key 0` at line 184 was a cascade from the missing PS request. PublishVideoJobTest's tries=3 assertion was independently stale after 03-06 deliberately raised tries to 20 under the row-backed 12-poll cap (D-10). The bounded-wait cap was NOT the mechanism: it defers publish_state at the cap by design and no wait was thrown in these tests."
fix: "Narrow split-only compatibility carve-out: dispatchJob() takes a `bool $fanOut = true` and the call site passes `fanOut: $split === null && ! is_array($progress['split'] ?? null)`, keeping split runs on the legacy synchronous path that finalizes the PS half and hands over. Ordinary new enqueues still fan out (test_new_enqueue_dispatches_fanout_job stays green). Added a split regression assertion and reconciled the video job tries assertion to 20. No `partial` state, no cap-time auto-reconcile, no webhook-precedence change."
verification: "Falsification: temporarily setting fanOut:false globally made SocialreinsSplitPublishTest 25/25 pass. After the carve-out: targeted 57/57 tests (split + video job + fan-out + golden + invariant, 525 assertions); PostsyncerOffTest 22/22 on rerun (timestamp flake confirmed, no source change); full suite 1731 tests / 1728 passed / 0 failures / 3 errors, exactly the pre-existing Windows symlink(2) + proc_open(/dev/null) errors; golden+invariant byte-unchanged (git diff --exit-code clean); pint --test exit 0; phpstan L7 0 errors."
files_changed: ["app/Actions/Postsyncer/EnqueuePostPublishAction.php", "tests/Feature/Socialreins/SocialreinsSplitPublishTest.php", "tests/Unit/Jobs/PublishVideoJobTest.php"]
