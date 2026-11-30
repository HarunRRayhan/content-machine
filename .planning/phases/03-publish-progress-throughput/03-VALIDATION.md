---
phase: "3"
slug: "publish-progress-throughput"
# status lifecycle: draft (seeded by plan-phase) → validated (set by validate-phase §6)
# audit-milestone §5.5 distinguishes NOT-VALIDATED (draft) from PARTIAL (validated + nyquist_compliant: false) (#2117)
status: draft
nyquist_compliant: false
wave_0_complete: false
created: "2026-11-30"
---

# Phase 3 — Validation Strategy

> Per-phase validation contract for feedback sampling during execution.
> Seeded from `03-RESEARCH.md` §Validation Architecture; task IDs are assigned by the planner.

---

## Test Infrastructure

| Property | Value |
|----------|-------|
| **Framework** | Pest 5.3.5 |
| **Config file** | `phpunit.xml` (Unit + Feature suites; no `DB_CONNECTION` override; `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`) |
| **Quick run command** | `php -d memory_limit=1G ./vendor/bin/pest --filter=<suite>` |
| **Full suite command** | `php -d memory_limit=1G ./vendor/bin/pest` (serial, dedicated PostgreSQL test DB) |
| **Gates** | `./vendor/bin/pint --test`; `./vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 7) |
| **Estimated runtime** | ~60–180 s filtered; ~10–20 min full suite |

---

## Sampling Rate

- **After every task commit:** Run the task's filtered Pest command plus `./vendor/bin/pint --test` and `./vendor/bin/phpstan analyse --memory-limit=1G` (CLAUDE.md).
- **After every plan wave:** Run `php -d memory_limit=1G ./vendor/bin/pest` (serial, dedicated PostgreSQL test DB).
- **Before `/gsd-verify-work`:** Full suite green, with `PublishPathGoldenTest` and `PublishInvariantsTest` unchanged from Phase 2.
- **Max feedback latency:** 180 s for filtered runs.

---

## Per-Task Verification Map

| Task ID | Plan | Wave | Requirement | Threat Ref | Secure Behavior | Test Type | Automated Command | File Exists | Status |
|---------|------|------|-------------|------------|-----------------|-----------|-------------------|-------------|--------|
| 3-01-02 | 03-01 | 1 | PUB-01 | T-3-01 | Corrupt/missing group row fails closed; no workspace-unsafe query | unit + feature (real DB) | `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTableTest.php --filter='fail_closed\|duplicate_checkpoint\|group_rows_order'` | ❌ Wave 0 | ⬜ pending |
| 3-03-02 | 03-03 | 2 | PUB-02 | T-3-02 | Bounded wait re-releases job with delay/attempt; cap → uncertain event, no state flip (PostSyncer path) | unit (interface fake) + job test | `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Jobs/PublishWaitRereleaseTest.php --filter='poll_cap\|uncertain\|fail_closed'` | ❌ Wave 0 | ⬜ pending |
| 3-02-02 | 03-02 | 1 | PUB-03 | T-3-03 | Sync bucket cannot consume publish reserve; 429 re-releases with Retry-After, no client sleep | unit (fake clock/cache) | `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php tests/Unit/Actions/Postsyncer/SyncScheduledPostsActionTest.php` | ❌ Wave 0 | ⬜ pending |
| 3-06-01 / 3-06-02 | 03-06 | 3 | PUB-02 | T-3-11 / T-3-12 | Video releases with same 12/13 cap and no lease writes; SocialReins poll fallback never overwrites a newer webhook | unit (job seam + interface fake) | `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Jobs/PublishWaitRereleaseTest.php --filter='video_wait\|socialreins_fallback'` | ❌ Wave 0 | ⬜ pending |
| 3-07-01 / 3-07-02 | 03-07 | 4 | PUB-04 | T-3-13 | Video fan-out dispatches one child per group, parent sole final writer, no lease columns, opt-in enqueue | unit + golden | `php -d memory_limit=1G ./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoFanoutTest.php tests/Unit/Actions/Postsyncer/EnqueueVideoPublishActionTest.php` | ❌ Wave 0 | ⬜ pending |
| 3-05-01 / 3-05-03 | 03-05 | 5 | PUB-04 | T-3-04 / T-3-10 | Exactly one public group under sibling concurrency; parent sole final writer; all-or-nothing | feature (real PostgreSQL, row locks + unique constraints) | `php -d memory_limit=1G ./vendor/bin/pest tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` | ❌ Wave 0 | ⬜ pending |
| 3-01-01 / 3-02-03 / 3-03-01 / 3-04-01 / 3-05-03 / 3-06-01 / 3-06-02 / 3-07-01 / 3-07-02 | all | 1-5 | ARCH-04 regression | T-3-04 / T-3-10 | Duplicate guard + fail-closed plan drift on post and video paths | golden + invariant | `php -d memory_limit=1G ./vendor/bin/pest --filter='PublishPathGoldenTest\|PublishInvariantsTest'` | ✅ existing, must stay UNCHANGED | ⬜ pending |
| 3-05-03 (phase gate) | all | 5 | PUB-01..04 | — | Full regression incl. console commands and SocialReins suites | full suite | `php -d memory_limit=1G ./vendor/bin/pest` | ✅ framework exists | ⬜ pending |

*Status: ⬜ pending · ✅ green · ❌ red · ⚠️ flaky*

---

## Wave 0 Requirements

- [ ] `database/migrations/<new>_create_publish_groups_table.php` — additive schema with unique `(subject_type, subject_id, slot, sequence)` index (D-01/D-07).
- [ ] `app/Models/PublishGroup.php` (if needed) — thin, workspace-scoped via `BelongsToWorkspace`; no repository layer (D-06).
- [ ] `tests/Unit/Support/Postsyncer/PublishStateTableTest.php` — dual-write + fail-closed invariants (PUB-01).
- [ ] `tests/Unit/Support/Postsyncer/PostsyncerClientBucketTest.php` plus a sync-action bucket test — publish reserve (PUB-03).
- [ ] `tests/Unit/Jobs/PublishWaitRereleaseTest.php` — delay/attempt hand-off and cap event (PUB-02).
- [ ] `tests/Feature/Postsyncer/PublishGroupFanoutConcurrencyTest.php` — real PostgreSQL sibling jobs (PUB-04).
- [ ] Shared concurrency fixtures (workspace + configured PostSyncer settings) under `tests/Concerns/` or `tests/Fixtures/`.
- [ ] Confirm test DB connection: `.env` must point `DB_CONNECTION=pgsql` at the disposable DB per `docs/getting-started/local.md` (`gsd-testing-pg` container was running at research time).

*Existing infrastructure (Pest, PostgreSQL test DB, golden/invariant suites) covers the framework; the files above are new test/schema scaffolding for this phase.*

---

## Manual-Only Verifications

| Behavior | Requirement | Why Manual | Test Instructions |
|----------|-------------|------------|-------------------|
| Publish-path PR merge gate | All | Process rule, not a test | After CI is green and self-review is done, paste the PR URL in Harun's chat and wait for an explicit go before squash-merge (CLAUDE.md shipping rules). |
| Live SocialReins webhook delivery | PUB-02 (webhook-first) | Tests must use `Http::fake`; no live provider calls | With a configured workspace, confirm a signed `socialreins/webhook/{workspace}` call settles the matching group row without a poll. |

---

## Validation Sign-Off

- [ ] All tasks have `<automated>` verify or Wave 0 dependencies
- [ ] Sampling continuity: no 3 consecutive tasks without automated verify
- [ ] Wave 0 covers all MISSING references
- [ ] No watch-mode flags
- [ ] Feedback latency < 180 s
- [ ] `nyquist_compliant: true` set in frontmatter

**Approval:** pending
