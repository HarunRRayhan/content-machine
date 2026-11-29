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
| 2-01-01 | 01 | 1 | ARCH-04 | T-2-01 / — | Guard + fail-closed hash stay identical post/video | unit (golden) | `./vendor/bin/pest --filter=PublishPathGoldenTest` | ❌ W0 | ⬜ pending |
| 2-01-02 | 01 | 1 | ARCH-04 | T-2-02 / — | Duplicate delivery after success creates no public group | unit (named) | `./vendor/bin/pest --filter=PublishInvariantsTest` | ❌ W0 | ⬜ pending |
| 2-01-03 | 01 | 1 | ARCH-01 | — | Observable publish behavior preserved before extraction | unit | `./vendor/bin/pest --filter=PublishPostActionTest` | ✅ | ⬜ pending |
| 2-02-01 | 02 | 2 | ARCH-03 | T-2-03 / — | Two narrow contracts, stateless factories and worker-safe provider bindings | unit | `./vendor/bin/pest --filter=ProviderClientContractTest` | ❌ W0 | ⬜ pending |
| 2-03-01 | 03 | 3 | ARCH-03 | T-2-04 / — | Clients injected via contracts; interface fakes drive the Actions and resolution is worker-safe | unit | `./vendor/bin/pest --filter=PublishPostActionContractFakeTest` | ❌ W0 | ⬜ pending |
| 2-03-02 | 03 | 3 | ARCH-03 | T-2-04 / — | Direct `new PublishPostAction(new PostPublishPlanner(...))` still works | unit | `./vendor/bin/pest --filter=PublishPostActionTest` | ✅ | ⬜ pending |
| 2-04-01 | 04 | 4 | ARCH-02 | T-2-05 / — | One path-aware PublishState applies guard/checkpoint fix to both paths | unit | `./vendor/bin/pest --filter=PublishStateTest` | ❌ W0 | ⬜ pending |
| 2-04-02 | 04 | 4 | ARCH-01/04 | T-2-06 / — | Extracted orchestrators green; recorder events survive after transaction | unit | `./vendor/bin/pest --filter=PublishPostActionInstrumentationTest` | ✅ | ⬜ pending |
| 2-05-01 | 05 | 5 | ARCH-01 | T-2-07 / — | Media + plan-reconciliation collaborators keep canonical hashing byte-identical | unit | `./vendor/bin/pest --filter=PublishPathGoldenTest` | ❌ W0 | ⬜ pending |

*Status: ⬜ pending · ✅ green · ❌ red · ⚠️ flaky*

---

## Wave 0 Requirements

- [ ] `tests/Unit/Actions/Postsyncer/PublishPathGoldenTest.php` — characterization baseline for ARCH-01/04 (D-17, D-20)
- [ ] `tests/Unit/Actions/Postsyncer/PublishInvariantsTest.php` — named guard + fail-closed hash tests for ARCH-04 (D-18)
- [ ] `tests/Unit/Support/Postsyncer/PublishStateTest.php` — shared state, post + video shapes for ARCH-02 (D-06)
- [ ] `tests/Unit/Support/Postsyncer/ProviderClientContractTest.php` — contract/factory resolution proof for ARCH-03 (D-09/D-10/D-11)
- [ ] `tests/Unit/Actions/Postsyncer/PublishPostActionContractFakeTest.php` — interface-faked client tests for ARCH-03 (D-19)
- [ ] `tests/Unit/Actions/Socialreins/PublishToSocialreinsActionContractFakeTest.php` — per-language interface-fake tests for ARCH-03 (D-11/D-19)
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
