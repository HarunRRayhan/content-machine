# Phase 3: Publish Progress & Throughput - Discussion Log

> **Audit trail only.** Do not use as input to planning, research, or execution agents.
> Decisions are captured in CONTEXT.md — this log preserves the alternatives considered.

**Date:** 2026-11-30
**Phase:** 3-Publish Progress & Throughput
**Areas discussed:** Progress table, Provider waits, Rate-limit fairness, Group fan-out

---

## Progress table

| Option | Description | Selected |
|--------|-------------|----------|
| One polymorphic table (Recommended) | Single `publish_groups` table for posts and videos, mirroring `socialreins_groups` | ✓ |
| Separate post/video tables | `post_publish_groups` and `video_publish_groups`, per CONCERNS.md | |
| Per-provider tables | Separate PostSyncer and SocialReins progress tables | |

**User's choice:** One polymorphic table (Recommended)

### JSON column cutover

| Option | Description | Selected |
|--------|-------------|----------|
| Dual-write, then drop later (Recommended) | Write table + JSON; drop JSON after all readers migrate | ✓ |
| Drop it in this phase | Migrate every reader and remove the column now | |
| Keep JSON only, table is a projection | Table is a read model; JSON stays authoritative | |

**User's choice:** Dual-write, then drop later (Recommended)

### Row granularity

| Option | Description | Selected |
|--------|-------------|----------|
| One row per publish group, both providers (Recommended) | Row per PostSyncer group and SocialReins group | ✓ |
| One row per platform target | Finer granularity, far more rows | |
| PostSyncer groups only in Phase 3 | Leave `socialreins_groups` alone; two stores | |

**User's choice:** One row per publish group, both providers (Recommended)

### In-flight publishes at deploy

| Option | Description | Selected |
|--------|-------------|----------|
| Finish on legacy path (Recommended) | Only new runs use the table; in-flight jobs finish on JSON | ✓ |
| Backfill rows, then resume | Migrate JSON to rows; next checkpoint reads the table | |
| Backfill and requeue everything | Restart all in-flight publishes | |

**User's choice:** Finish on legacy path (Recommended)

### Corrupt/partial rows

| Option | Description | Selected |
|--------|-------------|----------|
| Fail closed, leave state untouched (Recommended) | Stop, log + record event, manual reconciliation | ✓ |
| Self-heal from the JSON mirror | Rebuild the row and continue | |
| Reset the group and retry | Discard row and re-run the group | |

**User's choice:** Fail closed, leave state untouched (Recommended)

### Writer ownership

| Option | Description | Selected |
|--------|-------------|----------|
| Extend PublishState (Recommended) | Phase 2 collaborator owns JSON mirror + rows | ✓ |
| New PublishProgress collaborator | Separate class; PublishState keeps lease/guards | |
| Eloquent model + repository | Model with scopes called from orchestrators | |

**User's choice:** Extend PublishState (Recommended)

### Group identity

| Option | Description | Selected |
|--------|-------------|----------|
| Stable slot + sequence (Recommended) | Subject + group slot + sequence; payload hash stored separately | ✓ |
| Hash the group payload | Content-addressed key | |
| Run token + index | Run token plus group index | |

**User's choice:** Stable slot + sequence (Recommended)

**Notes:** After two "More questions" checks, the user selected "Next area".

---

## Provider waits

| Option | Description | Selected |
|--------|-------------|----------|
| Short polls + re-release (Recommended) | Short poll, release with delay + attempt counter | ✓ |
| Provider webhook completion | New signed callback endpoint (PostSyncer support unverified) | |
| Separate wait job | Blocking GET moved to a lightweight job | |

**User's choice:** Short polls + re-release (Recommended)

### SocialReins completion

| Option | Description | Selected |
|--------|-------------|----------|
| Webhook-first, poll as fallback (Recommended) | Existing ApplySocialreinsWebhookAction + bounded poll | ✓ |
| Uniform polling for both providers | Same loop for both providers | |
| Webhook only | Drop status polling on SocialReins | |

**User's choice:** Webhook-first, poll as fallback (Recommended)

### Resume mechanics

| Option | Description | Selected |
|--------|-------------|----------|
| Same job, re-released with delay (Recommended) | Job releases itself with delay + attempt counter | ✓ |
| Dedicated wait/resume job | Separate job per waiting group | |
| Laravel job backoff array | Existing backoff = [10, 60, 300] | |

**User's choice:** Same job, re-released with delay (Recommended)

### Retry cap

| Option | Description | Selected |
|--------|-------------|----------|
| Mark uncertain, manual reconcile (Recommended) | Leave state untouched; operator reconcile command | ✓ |
| Fail the publish outright | Flip to failed | |
| Auto-reconcile via provider API | Final reconciliation call settles automatically | |

**User's choice:** Mark uncertain, manual reconcile (Recommended)

**Notes:** User selected "Next area" at the first check.

---

## Rate-limit fairness

| Option | Description | Selected |
|--------|-------------|----------|
| Separate buckets, publish reserve (Recommended) | Publish bucket with reserved share; sync capped separately | ✓ |
| Publish-priority gating | Sync yields when publishes are queued | |
| Time-sliced windows | Alternate fixed windows | |

**User's choice:** Separate buckets, publish reserve (Recommended)

### Bucket location

| Option | Description | Selected |
|--------|-------------|----------|
| Inside provider clients (Recommended) | Buckets in PostsyncerClient/SocialreinsClient behind Phase 2 contracts | ✓ |
| New ProviderRateLimiter service | Dedicated service injected into Actions and clients | |
| Laravel RateLimiter named limiters | RateLimiter::for() in a ServiceProvider | |

**User's choice:** Inside provider clients (Recommended)

### 429 handling

| Option | Description | Selected |
|--------|-------------|----------|
| Re-release with Retry-After (Recommended) | Release the job with provider delay | ✓ |
| Bounded sleep in the client | Keep in-client backoff up to 120s | |
| Fail immediately | Treat 429 as failed publish | |

**User's choice:** Re-release with Retry-After (Recommended)

### Bucket scope

| Option | Description | Selected |
|--------|-------------|----------|
| Global per provider (Recommended) | One publish + one sync bucket per provider | ✓ |
| Per workspace | Bucket per workspace | |
| Per provider language/token | Bucket per language token / workspace token | |

**User's choice:** Global per provider (Recommended)

**Notes:** User selected "Next area" at the first check.

---

## Group fan-out

| Option | Description | Selected |
|--------|-------------|----------|
| Parent + one child job per group (Recommended) | Parent enqueues group jobs and aggregates | ✓ |
| Independent per-group jobs | Last child flips final state | |
| Keep serial groups, bounded waits only | No fan-out in Phase 3 | |

**User's choice:** Parent + one child job per group (Recommended)

### Finalization owner

| Option | Description | Selected |
|--------|-------------|----------|
| Parent aggregator (Recommended) | Sole writer of final publish_state | ✓ |
| Last child via atomic counter | Each child decrements a locked counter | |
| DB trigger / model observer | Database reacts when all rows settle | |

**User's choice:** Parent aggregator (Recommended)

### Partial failure outcome

| Option | Description | Selected |
|--------|-------------|----------|
| Whole item fails, no state flip (Recommended) | All-or-nothing; no new partial state | ✓ |
| Allow partial success state | Add publish_state = 'partial' | |
| Retry the failed group until settled | Hold final state open indefinitely | |

**User's choice:** Whole item fails, no state flip (Recommended)

### Duplicate-guard proof

| Option | Description | Selected |
|--------|-------------|----------|
| Concurrent Pest tests on real DB (Recommended) | Sibling jobs against PG test DB with unique keys + row locks | ✓ |
| Unique constraint + static check | DB key + CI query guard only | |
| Interface-faked unit tests only | Fake client contract, assert guard calls | |

**User's choice:** Concurrent Pest tests on real DB (Recommended)

### Lease ownership

| Option | Description | Selected |
|--------|-------------|----------|
| Per-group lease on the row (Recommended) | Each child claims its group; parent lease covers aggregation | ✓ |
| Share the parent lease | Children inherit parent's lease/run token | |
| No child lease, rely on unique key | Unique key + idempotency only | |

**User's choice:** Per-group lease on the row (Recommended)

**Notes:** User asked for more questions after the first check, answered one more, then selected "Ready for context".

---

## the agent's Discretion

No explicit "you decide" answers. Discretion was granted implicitly on: exact table/column names and payload shape, poll interval and cap values within the job timeout, bucket sizes and reserve ratio, child-job payload shape and completion detection, and the exact set of concurrent test scenarios — as recorded in CONTEXT.md.

## Deferred Ideas

None raised as new capabilities. Explicitly deferred boundaries: dropping the JSON column (follow-up after Phase 3), PostSyncer webhook completion (if provider support is confirmed), routing rules (Phase 4), and the `publish_driver` cutover flip (operational decision).
