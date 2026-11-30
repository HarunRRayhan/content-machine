# Phase 3 — API Coverage Decision

No external API integration: this phase only tunes wait, retry and rate-limit mechanics inside already-installed provider clients; no new provider capability, endpoint, SDK or MCP surface is added.

## Why this is a valid opt-out

- The deterministic detector returned `detected: false` on the ROADMAP Phase 3 section plus the phase-scope description (`signals: []`).
- `composer.json` is unchanged; no package install occurs in this phase (03-RESEARCH.md, Package Legitimacy Audit).
- Provider credentials remain encrypted per workspace in `workspaces.settings`; no new env var, dashboard configuration or external account is needed.
- D-08 explicitly rejects a new PostSyncer webhook integration; D-13 rejects a new provider seam; D-09 reuses the existing signed `ApplySocialreinsWebhookAction`.
- The only code paths touched are the request timeout, bucket counters, job re-release and checkpoint rows for capabilities the clients already expose.
