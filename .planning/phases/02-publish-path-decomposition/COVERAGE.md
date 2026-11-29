# Phase 2 — Coverage Declarations

## External API Coverage

No external API integration: Phase 2 is a behavior-preserving refactor of already-integrated
PostSyncer/SocialReins HTTP clients. No new provider, SDK, endpoint, OAuth flow, or webhook is
introduced. The `app/Contracts` seams only relocate existing client call sites behind interfaces
(D-09–D-12), and the api-coverage detector reported `detected: false` for this phase's scope. The
full existing capability surface is inventoried in `02-RESEARCH.md` §Pattern 2
(`PostsyncerClient`: `listWorkspaces`, `listAccounts`, `listAllAccounts`, `uploadFromUrls`,
`uploadFilesFromUrls`, `createPost`, `updatePost`, `deletePost`, `getPost`, `getPostWithAccountDetails`,
`getPostAnalytics`, `rateLimitRemaining`; `SocialreinsClient`: `createGroup`, `group`, `retryGroup`,
`lookupKey`, `deletePost`, `post`, `updatePost`) and is narrowed per D-12 to methods publish Actions
call today. A seal-time API-coverage capability matrix is therefore not applicable.

## Specless Fallback Edge Coverage (source of `must_haves.truths`)

No phase SPEC exists, so the deterministic edge probe over ARCH-01..04 supplies the acceptance
truths. All 10 applicable edges resolved with verification `explicit`; every resolution is lifted
into a plan's `must_haves.truths` without silent drops.

| Requirement | Category | Status | Verification | Resolution (lifted into must-haves) |
|-------------|----------|--------|--------------|-------------------------------------|
| ARCH-01 | adjacency | resolved | explicit | After each extraction PR, the two adjacent states (before vs after) produce the same observable publish outcome; PublishPathGoldenTest passes unchanged after every PR. |
| ARCH-01 | empty | resolved | explicit | A null or empty publish_progress payload is handled identically by extracted collaborators; golden suite pins an empty-progress scenario on both post and video paths. |
| ARCH-01 | ordering | resolved | explicit | Publish-event stage order (claim -> checkpoint -> retry -> finalize) and provider call sequence remain stable after extraction; instrumentation tests assert stage order. |
| ARCH-02 | boundary | resolved | explicit | PublishState branches at the exact post/video boundary: post lease checks apply only when publish_claimed_at/publish_lease_id are present; video never requires them; PublishStateTest covers both shapes. |
| ARCH-02 | precision | resolved | explicit | Run-token comparison stays hash_equals on the exact string and plan hash stays byte-identical canonical JSON; golden plan-drift scenario fails closed on any change. |
| ARCH-03 | boundary | resolved | explicit | Both contracts resolve in HTTP and queue-worker context without CurrentWorkspace; provider binding never aborts when the request singleton is absent; tested by an interface-faked queue test. |
| ARCH-03 | precision | resolved | explicit | SocialReins forLanguage() returns a client bound to the exact requested language token; interface-faked tests assert language pass-through per call site. |
| ARCH-04 | adjacency | resolved | explicit | A duplicate delivery immediately after finalize is a no-op on both paths; no second public group is created; PublishInvariantsTest names this case. |
| ARCH-04 | empty | resolved | explicit | Empty or absent postsyncer.groups data cannot silently bypass the duplicate guard; invariant tests include a no-groups case with publish_state = succeeded. |
| ARCH-04 | ordering | resolved | explicit | The duplicate guard runs before claim and before any provider create on both orchestrators; the fail-closed hash check runs before any progress write; invariant tests assert both orderings. |

Coverage: applicable 10, resolved 10, unresolved 0, unclassified 0 (explicit 10, backstop 0).
