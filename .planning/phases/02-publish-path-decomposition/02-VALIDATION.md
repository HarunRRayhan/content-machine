---
phase: "2"
slug: "publish-path-decomposition"
status: draft
nyquist_compliant: false
wave_0_complete: false
created: "2026-11-30"
---

# Phase 2 — Validation Strategy

> Per-phase validation contract for feedback sampling during execution.

---

## Test Infrastructure

| Property | Value |
|----------|-------|
| **Framework** | Pest ^5.1 + pest-plugin-laravel (PHP 8.3+, Laravel 13) |
| **Config file** | `phpunit.xml`; bootstrap `tests/Pest.php` (RefreshDatabase per class) |
| **Quick run command** | `./vendor/bin/pest --filter=PublishStateTest` (narrow to touched suite) |
| **Full suite command** | `./vendor/bin/pest` (serial, dedicated PostgreSQL test DB) |
| **Estimated runtime** | ~120 seconds for full suite (single-operator volume) |

---

## Sampling Rate

- **After every task commit:** Run `./vendor/bin/pest --filter=<touched suite>` plus `./vendor/bin/pint --test`
- **After every plan wave:** Run `./vendor/bin/pest`, `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --memory-limit=1G`
- **Before `/gsd-verify-work`:** Full suite must be green
- **Max feedback latency:** 120 seconds

---

## Per-Task Verification Map

| Task ID | Plan | Wave | Requirement | Threat Ref | Secure Behavior | Test Type | Automated Command | File Exists | Status |
|---------|------|------|-------------|------------|-----------------|-----------|-------------------|-------------|--------|
| 2-01-01 | 01 | 1 | ARCH-01/04 | T-2-01 | Golden baseline pins post/video publish outcome before any extraction | unit (golden) | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` | ❌ W0 | ⬜ pending |
| 2-01-02 | 01 | 1 | ARCH-04 | T-2-02 | Duplicate guard + named fail-closed hash tests on both paths | unit (named) | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` | ❌ W0 | ⬜ pending |
| 2-01-03 | 01 | 1 | ARCH-01 | — | Existing monolith suites green pre-extraction | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionTest.php` | ✅ | ⬜ pending |
| 2-02-01 | 02 | 2 | ARCH-03 | T-2-03 | Two narrow contracts; clients implement forConfig/forLanguage | unit | `./vendor/bin/pest tests/Unit/Support/Postsyncer/ProviderClientContractTest.php` | ❌ W0 | ⬜ pending |
| 2-02-02 | 02 | 2 | ARCH-03 | T-2-03 | Stateless provider bindings resolve on queue workers, no CurrentWorkspace | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php` | ✅ | ⬜ pending |
| 2-03-01 | 03 | 3 | ARCH-03 | T-2-04 | Clients injected via contracts; interface fake drives handle(); direct new still works | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` | ❌ W0 | ⬜ pending |
| 2-03-02 | 03 | 3 | ARCH-03 | T-2-04 | Remaining publish sites use seams; both publish-path suite directories green | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/ tests/Unit/Actions/Socialreins/` | ✅ | ⬜ pending |
| 2-04-01 | 04 | 4 | ARCH-02 | T-2-05 | One path-aware PublishState: post checkpoint, no video lease step | unit | `./vendor/bin/pest tests/Unit/Support/Postsyncer/PublishStateTest.php` | ❌ W0 | ⬜ pending |
| 2-04-02 | 04 | 4 | ARCH-01/02 | T-2-06 | Video shares PublishState; recorder events emitted after transaction | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishVideoActionInstrumentationTest.php` | ✅ | ⬜ pending |
| 2-04-03 | 04 | 4 | ARCH-01/04 | T-2-07 | Extraction PR green; hash check staged once in PublishState; named invariant + golden drift green at this PR | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` | ✅ (W0 deps) | ⬜ pending |
| 2-05-01 | 05 | 5 | ARCH-01/02/04 | T-2-08 / T-2-09 | PlanReconciler becomes SOLE final hash owner; post staged copy deleted; byte-identical hash | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` | ✅ (W0 deps) | ⬜ pending |
| 2-05-02 | 05 | 5 | ARCH-02/04 | T-2-08 | Every staged comparison removed from PublishState; video routes to PlanReconciler; invariant green at both PRs | unit | `./vendor/bin/pest tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php tests/Unit/Actions/Postsyncer/PublishVideoActionTest.php` | ✅ (W0 deps) | ⬜ pending |
| 2-05-03 | 05 | 5 | ARCH-01 | T-2-10 | Media resolution relocated; single-owner final gate; full suite green | unit | `./vendor/bin/pest tests/Unit/Support/Postsyncer/MediaResolutionTest.php` | ❌ W0 | ⬜ pending |

*Status: ⬜ pending · ✅ green · ❌ red · ⚠️ flaky*

### Single-owner invariant (fail-closed plan-hash check)

Plan 04 stages every `$progress['plan_hash']` comparison in `PublishState` as a behavior-preserving
step — one home at PR 2, with the named fail-closed invariant and golden plan-drift tests green.
Plan 05 creates `PlanReconciler` as the **single final owner** and explicitly deletes the staged
copies out of `PublishState` (and updates `PublishStateTest` accordingly) — still one home at PR 3,
with the same named invariant and golden drift tests green. The check is relocated, never duplicated
or dropped; see tasks 2-04-03, 2-05-01, 2-05-02 and threats T-2-07 / T-2-08.

---

## Wave 0 Requirements

- [ ] `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` — characterization baseline for ARCH-01/04 (D-17, D-20)
- [ ] `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` — named guard + fail-closed hash tests for ARCH-04 (D-18)
- [ ] `tests/Unit/Support/Postsyncer/PublishStateTest.php` — shared state, post + video shapes for ARCH-02 (D-06)
- [ ] `tests/Unit/Support/Postsyncer/ProviderClientContractTest.php` — contract/factory resolution proof for ARCH-03 (D-09/D-10/D-11)
- [ ] `tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` — interface-faked client tests for ARCH-03 (D-19)
- [ ] `tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php` — per-language interface-fake tests for ARCH-03 (D-11/D-19)
- [ ] `tests/Unit/Support/Postsyncer/MediaResolutionTest.php` — relocated media-resolution collaborator tests for ARCH-01 (D-13)
- [ ] Pre-flight check that the dedicated PostgreSQL test DB is reachable (research assumption A4; `pg_isready`/`psql` not on PATH)
- [ ] No framework install needed — Pest, Pint, PHPStan already in `vendor/`

---

## Manual-Only Verifications

| Behavior | Requirement | Why Manual | Test Instructions |
|----------|-------------|------------|-------------------|
| Each publish-path PR has Harun's explicit in-chat go before merge | ARCH-01..04 (D-16) | Approval is a chat process gate, not a code assertion | Confirm the in-chat approval for that specific PR before merging; one approval does not cover the series |

---

## Validation Sign-Off

- [ ] All tasks have `<automated>` verify or Wave 0 dependencies
- [ ] Sampling continuity: no 3 consecutive tasks without automated verify
- [ ] Wave 0 covers all MISSING references
- [ ] No watch-mode flags
- [ ] Feedback latency < 120s
- [ ] `nyquist_compliant: true` set in frontmatter

**Approval:** pending 2026-11-30
