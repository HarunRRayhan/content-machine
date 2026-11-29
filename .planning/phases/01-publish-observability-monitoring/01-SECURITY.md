---
phase: "01"
slug: "publish-observability-monitoring"
status: verified
# threats_open = count of OPEN threats at or above workflow.security_block_on severity (the blocking gate)
threats_open: 0
asvs_level: 1
created: "2026-11-29"
---

# Phase 01 — Security

> Per-phase security contract: threat register, accepted risks, and audit trail.
> Verified from the plan-time threat registers in all eight PLAN.md files (01-01 … 01-08)
> against the implemented code; no SUMMARY.md `## Threat Flags` sections were present.
> Re-audited 2026-11-29 after the gap-closure wave added T-01-11 … T-01-14.

---

## Trust Boundaries

| Boundary | Description | Data Crossing |
|----------|-------------|---------------|
| queue worker → publish_events / publish log | Publish code (exceptions, crafted content metadata) crosses into the observability store and JSON log stream | Correlation ids, stage, status, duration, whitelisted payload only |
| publish_events payload → third-party | Nothing crosses outward in plan 01-01; the whitelist rule prevents future leakage | No provider keys, workspace tokens, bodies, or config objects |
| provider HTTP responses → publish_events | Untrusted PostSyncer/SocialReins error responses cross into event payloads | HTTP status, waited seconds, endpoint path only |
| parallel publish jobs → publish_events | Concurrent client/action-level event writes cross into the shared table | Append-only rows; recorder failures swallowed |
| scheduler command → Telegram SaaS | Watchdog alert text crosses to a third-party messaging service | Content id, type, title, publish_state, hours in state |
| scheduler command → publish_events / Post / Video | Watchdog queries (read-only) and the retention prune (destructive capability) cross the production data store | Detection signals; bounded Eloquent deletes beyond the 90-day window |
| publish path → Sentry SaaS | Exceptions plus attached context cross to a third-party error tracker | Seven whitelisted correlation ids; PII off; no secrets |
| app `.env` → Railway deployment | The DSN is an app-runtime credential, distinct from `.secrets/` infra tokens (ADR-0002) | Empty example key only; real DSN set in Railway app env |
| browser (user) → dashboard route | Unauthenticated/unverified requests and manipulated `?period=` cross into workspace-scoped aggregates | Validated scalar period; workspace-scoped SQL |
| workspace A session → workspace B data | Cross-tenant read is blocked by the middleware chain and explicit `workspace_id` scoping | No cross-workspace event rows in props or aggregates |
| browser (period reload) → inline error state | HTTP/network/validation failures cross from Inertia into the observability page's `loadFailed` state | Static UI-SPEC copy only — no response body, exception text or headers; plain React text, no `dangerouslySetInnerHTML` |
| scheduler recipient resolution → watchdog day-key claim | Owner lookup crosses before the atomic D-15 dedup key is consumed | No recipient ⇒ no key claimed; happy path keeps day key + outbox `logical_key` dedup |
| queue worker `failed()` hook → publish_events | Retry-exhaustion context crosses into the observability store after the ownership transaction commits | Whitelisted correlation ids only; same-run existence guard blocks duplicate/foreign terminal rows |

---

## Threat Register

| Threat ID | Category | Component | Severity | Disposition | Mitigation | Status |
|-----------|----------|-----------|----------|-------------|------------|--------|
| T-01-01 | Information Disclosure | PublishEventData payload / publish log channel | high | mitigate | `PublishEventData` readonly DTO with fixed named constructors and snake_case `toArray()` whitelist (ids/stages/statuses/durations only); no config/client objects, exception messages, or stack traces. Whitelist tests in post/video/SocialReins instrumentation suites. | closed |
| T-01-02 | Tampering | publish JSON log stream | low | mitigate | `config/logging.php` `publish` channel: Monolog StreamHandler → `php://stderr` with hardcoded `JsonFormatter` (not env-selectable); payloads carry ids/statuses, never raw bodies, so crafted content cannot forge JSON lines. | closed |
| T-01-03 | Repudiation | recorder write path | medium | mitigate | `PublishEventRecorder::record()` emits the log line first, then best-effort DB write in `try/catch(Throwable)`; D-07 tests prove swallow, rollback survival, and no-transaction-join. | closed |
| T-01-SC | Tampering | composer installs (phase-wide: sentry/sentry-laravel) | high | mitigate | `01-RESEARCH.md` Package Legitimacy Audit marks sentry/sentry-laravel OK (official repo, MIT, 4.31.0 stable); `composer.lock` pins 4.31.0, explicit `^4.31.0` constraint blocks the 5 beta line; recharts flagged SUS was rejected (hand-styled bars, zero new npm deps). | closed |
| T-01-04 | Information Disclosure | provider_http event payloads (both clients) | medium | mitigate | `::providerHttp()` whitelists provider/status/waited_seconds/path; both clients' `recordProviderHttp()` helpers no-op unless recorder **and** workspaceId are present, so unmodified call sites stay inert and retry/exception behavior is unchanged. Payload-key tests assert no body/token/key keys. | closed |
| T-01-05 | Denial of Service (operator attention) | watchdog alert delivery | medium | mitigate | `Cache::add('watchdog:{condition}:{type}:{id}:{Y-m-d}')` atomic day guard plus outbox `logical_key` encoding content+date; `withoutOverlapping(2)` serialization; two runs in a day queue exactly one alert (feature test). | closed |
| T-01-06 | Tampering | PrunePublishEventsCommand delete scope | medium | mitigate | Cutoff read from `config/observability.retention.days`, strict `created_at < cutoff`, bounded 500-row Eloquent delete batches (no raw/destructive schema commands), `--dry-run` rehearsal, frozen-clock boundary tests proving the exactly-90-day row survives; daily `withoutOverlapping(10)`. | closed |
| T-01-07 | Information Disclosure | Sentry event payloads (context/tags/PII) | high | mitigate | `config/sentry.php`: DSN from env with empty default, `send_default_pii` false, `traces_sample_rate` 0; `SentryPublishErrorContext` attaches exactly the seven D-10 id fields; no real DSN committed (`git grep` clean), DSN belongs in Railway app env, not `.secrets/`. | closed |
| T-01-08 | Denial of Service | Sentry quota exhaustion silencing OBS-04 | low | accept | Accepted risk recorded in the Accepted Risks Log (plan 01-04 disposition; tracing off, SDK-default error sampling, DSN-unset inert mode, publish log channel as forensic floor). | closed |
| T-01-09 | Information Disclosure | /dashboard/observability cross-workspace exposure | high | mitigate | Route inside the existing `auth` + `verified` + `SetCurrentWorkspace` group; controller `abort_if` workspace guard; all three aggregate queries scope `workspace_id` explicitly; isolation tests prove workspace B's events never reach workspace A's props or numbers. No /api/v1 or MCP surface added. | closed |
| T-01-10 | Tampering | ObservabilityPeriodRequest period parameter | low | mitigate | Server-side FormRequest `in:today,7,30,90` with default `7`; unknown values normalized to null so a GET load degrades to the documented default without reaching the aggregate query (ASVS V5). | closed |
| T-01-11 | Information Disclosure | Observability metrics failure state (`reload-options.ts` + inline alert) | low | mitigate | `buildPeriodReloadOptions()` converges `onError`/`onHttpException`/`onNetworkError` onto one `loadFailed` setter; `onHttpException` returns `false` only (suppresses the generic dialog, fabricates no success). The alert at `index.tsx:137-155` renders static UI-SPEC copy via plain React text — no response body, exception text, headers or `dangerouslySetInnerHTML`. Six `node:test` cases prove the wiring. | closed |
| T-01-12 | Denial of Service (operator attention) | `PublishWatchdogCommand::alertFor` dedup ordering | high | mitigate | `df6cde6` moves `$workspace`/`$owner` resolution and the no-recipient early return BEFORE `$key`/`$ttl` construction and `Cache::add()`; a recipient-less condition cannot burn the day key, so the next same-day run after an owner appears still alerts. D-15 two-layer dedup preserved; regression test fails on the pre-fix order; command remains observe-only. | closed |
| T-01-13 | Repudiation | Retry-exhausted publish terminal accounting | high | mitigate | `PublishPostJob::failed()` captures owned context inside the lock transaction and emits exactly one guarded `finalize(outcome: 'failed')` through `PublishEventRecorder` AFTER commit (`1f43e92`), with workspace/content/run/operation/job correlation. The row feeds the success-rate failure bucket and the watchdog exhausted condition; e2e feature test proves `attempts=1, failed=1, rate=0` plus one outbox alert. | closed |
| T-01-14 | Tampering | Duplicate or foreign `finalize` rows from `failed()` | low | mitigate | Record only when `$recorded === true && $terminalContext !== null` (stale run, wrong lease, succeeded and SocialReins handoff all return early) and no `finalize` row exists for that `publishable_type + id + run_token`; `PublishEventData` whitelist keeps exception messages, bodies and credentials out of the payload (ASVS V7). Dedup/durability tests green. | closed |

*Status: open · closed · open — below high threshold (non-blocking)*
*Severity: critical > high > medium > low — only open threats at or above workflow.security_block_on count toward threats_open*
*Disposition: mitigate (implementation required) · accept (documented risk) · transfer (third-party)*

---

## Accepted Risks Log

| Risk ID | Threat Ref | Rationale | Accepted By | Date |
|---------|------------|-----------|-------------|------|
| AR-01 | T-01-08 | Free-tier single-operator volume with tracing disabled (`traces_sample_rate` 0) and SDK-default error sampling; DSN unset keeps dev/test inert. A2's fallback is sample-rate tuning within D-09 discretion. Accepted because a silent Sentry cannot mask incidents — the publish log channel is the forensic floor (D-07). | Phase plan 01-04 approved threat register (user-deferred DSN provisioning 2026-11-23) | 2026-11-23 |

*Accepted risks do not resurface in future audit runs.*

---

## Security Audit Trail

| Audit Date | Threats Total | Closed | Open | Run By |
|------------|---------------|--------|------|--------|
| 2026-11-29 | 11 | 11 | 0 | gsd-security-auditor (inline auditor role; no subagent tool in this runtime) |
| 2026-11-29 (gap-closure re-audit) | 15 | 15 | 0 | gsd-security-auditor (inline auditor role; no subagent tool in this runtime) |

*Verification (gap-closure re-audit): plan-time registers from all 8 PLAN.md files, summary threat flags
(none), implementation grep/read checks at ASVS L1 (`block_on: high`), and the full gate trio. The four new
threats T-01-11 … T-01-14 were each traced to their cited code: the failure-channel helper + static alert,
the reordered `alertFor()` key claim, and `PublishPostJob::failed()`'s post-commit guarded recorder write.
16 mapped test files green — 37 PHP tests / 230 assertions plus 6/6 `node:test` cases; full suite
1651 tests / 1648 passed with only the 3 documented Windows-platform-only failures (symlink ×2,
`proc_open(/dev/null)` ×1). Pint: pass. PHPStan level 7: 0 errors. `types:check`: exit 0.*

*Prior verification (same date, pre-gap-closure, preserved): plan-time register (5 PLAN.md files), summary
threat flags (none), implementation grep/read checks at ASVS L1, and the full gate trio. 13 threat-mapped
test files plus full suite: 1641/1645 passed — 3 documented Windows-platform-only failures and one
transient DB connection error that passed 25/25 on isolated re-run.*

---

## Sign-Off

- [x] All threats have a disposition (mitigate / accept / transfer)
- [x] Accepted risks documented in Accepted Risks Log
- [x] `threats_open: 0` confirmed (15/15 threats closed, incl. T-01-11 … T-01-14)
- [x] `status: verified` set in frontmatter

**Approval:** SECURED — re-verified 2026-11-29 after the gap-closure wave. No open threats at or
above `block_on: high`; the two high-severity new threats (T-01-12 watchdog dedup ordering, T-01-13
terminal accounting) have code + regression-test evidence, and the two low-severity ones (T-01-11,
T-01-14) are closed at ASVS L1. Threat flags from the three gap-closure SUMMARYs: none.
