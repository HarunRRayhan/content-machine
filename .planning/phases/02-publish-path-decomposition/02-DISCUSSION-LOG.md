# Phase 2: Publish Path Decomposition - Discussion Log

> **Audit trail only.** Do not use as input to planning, research, or execution agents.
> Decisions are captured in `02-CONTEXT.md` — this log preserves the alternatives considered.

**Date:** 2026-11-30
**Phase:** 2-Publish Path Decomposition
**Areas discussed:** Shared publish-state shape, Client contract granularity, Extraction order & PR pacing, Invariant test strategy

---

## Shared publish-state shape

| Option | Description | Selected |
|--------|-------------|----------|
| Collaborator class | Dedicated class under `app/Support/Postsyncer/`, injected into both Actions | ✓ |
| Trait in `app/Concerns/` | Follows `BelongsToWorkspace`/`RecordsHistory` precedent; Actions still own state | |
| Shared base class | Both Actions extend it; couples constructor signatures | |

**User's choice:** Collaborator class.

| Option | Description | Selected |
|--------|-------------|----------|
| Own the write | Collaborator reads/checkpoints/saves progress inside the transaction | ✓ |
| Pure helpers only | Actions keep transactions; collaborator offers stateless helpers | |

**User's choice:** Own the write.

| Option | Description | Selected |
|--------|-------------|----------|
| In the shared collaborator | One home called by both post and video orchestrators | ✓ |
| Dedicated Guard class | Separate injected Guard/Policy object | |
| Stay in each Action | Preserves current call shape; keeps hand-mirroring risk | |

**User's choice:** In the shared collaborator.

| Option | Description | Selected |
|--------|-------------|----------|
| Constructor injection | Config/workspace/recorder injected when built in `handle()` | ✓ |
| Per-call parameters | Collaborator stays stateless; more params per call | |

**User's choice:** Constructor injection.

**Check:** "More questions about Shared publish-state shape?" → **More questions** (continued deeper).

| Option | Description | Selected |
|--------|-------------|----------|
| `PublishState` | Lease, progress persistence and guards in one class | ✓ |
| `PublishStateMachine` | Explicit transition methods; larger API surface | |
| Split in two | `LeaseManager` + `ProgressCheckpointer` | |

**User's choice:** `PublishState`.

| Option | Description | Selected |
|--------|-------------|----------|
| One class, path-aware | Single implementation handles both post/video progress shapes | ✓ |
| Shared core + thin adapters | Allows path quirks; more moving parts | |

**User's choice:** One path-aware class.

| Option | Description | Selected |
|--------|-------------|----------|
| Emit via recorder | `PublishState` emits through injected `PublishEventRecorder` at checkpoint points | ✓ |
| Return descriptors | Action records them; timing/correlation logic splits | |

**User's choice:** Emit via recorder.

| Option | Description | Selected |
|--------|-------------|----------|
| Concrete collaborator | Internal domain class; Contracts reserved for external systems | ✓ |
| Bind an interface too | Uniform fakeability; wider interface surface | |

**User's choice:** Concrete collaborator.

**Check:** "More questions about Shared publish-state shape?" → **Next area**.

---

## Client contract granularity

| Option | Description | Selected |
|--------|-------------|----------|
| Two per-client contracts | `PostsyncerClientContract` + `SocialreinsClientContract` | ✓ |
| One publish-driver contract | Single interface with two implementations; hides divergent APIs | |
| Contracts for tests only | Thin test fakes only; fails ARCH-03's injection requirement | |

**User's choice:** Two per-client contracts.

| Option | Description | Selected |
|--------|-------------|----------|
| `app/Contracts/` | CLAUDE.md dependency-inversion boundary; named in the concerns audit | ✓ |
| `app/Support/*/*Contract.php` | Beside implementations (Telegram/AI/Pexels precedent) | |

**User's choice:** `app/Contracts/`.

| Option | Description | Selected |
|--------|-------------|----------|
| Factory method on contract | `forLanguage()`/`withLanguage()` on injected base client | ✓ |
| Inject a factory contract | Separate factory interface; one more binding | |
| Keep concrete instantiation inside client | Contract covers single-language calls only | |

**User's choice:** Factory method on contract.

| Option | Description | Selected |
|--------|-------------|----------|
| Narrow publish-only methods | Add methods when a second consumer needs them | ✓ |
| Full current public surface | Easier full swap; large fake surface | |

**User's choice:** Narrow publish-only methods.

**Check:** "More questions about Client contract granularity?" → **Next area**.

---

## Extraction order & PR pacing

| Option | Description | Selected |
|--------|-------------|----------|
| Shared publish state first | Foundation both paths share; highest-drift risk | ✓ |
| Media resolution | Lowest-risk extraction to build confidence | |
| Plan reconciliation | Complex rebase logic while context is fresh | |

**User's choice:** Shared publish state first.

| Option | Description | Selected |
|--------|-------------|----------|
| Sequential merges, one per PR | Full suites green before the next extraction starts | ✓ |
| Stacked PRs, batch review | Faster gate cycles; less isolation | |

**User's choice:** Sequential merges, one per PR.

| Option | Description | Selected |
|--------|-------------|----------|
| Separate PR first | Interfaces + bindings, no behavior change, then extract state | ✓ |
| Same PR as first extraction | Fewer PRs; mixes two changes | |
| After all state extractions | Finish extractions, then swap clients last | |

**User's choice:** Separate PR first.

| Option | Description | Selected |
|--------|-------------|----------|
| Each PR gets its own go | Strict CLAUDE.md gate for every publish-path PR | ✓ |
| One go for the whole series | Approve stack once, then merge each green PR | |

**User's choice:** Each PR gets its own go.

**Check:** "More questions about Extraction order & PR pacing?" → **Next area**.

---

## Invariant test strategy

| Option | Description | Selected |
|--------|-------------|----------|
| Characterization tests first | Capture current behavior before extraction; re-run after each PR | ✓ |
| Fresh invariant tests per PR | Targeted tests as you go; no legacy baseline | |
| Existing suites + review only | Lowest effort; weakest proof | |

**User's choice:** Characterization tests first.

| Option | Description | Selected |
|--------|-------------|----------|
| The two named ones | Duplicate-delivery guard + fail-closed plan-hash check | ✓ |
| Broader invariant suite | Also lease expiry, run-token, checkpoint rebasing, idempotency keys | |

**User's choice:** The two named ones.

| Option | Description | Selected |
|--------|-------------|----------|
| Add alongside, migrate incrementally | New interface-faked tests; old suites migrate per extraction | ✓ |
| Migrate all tests first | One big upfront diff; clean baseline | |
| Leave old tests on `Http::fake` | Least churn; ARCH-03 only partly true | |

**User's choice:** Add alongside, migrate incrementally.

| Option | Description | Selected |
|--------|-------------|----------|
| Keep permanently | Golden tests become the regression suite | ✓ |
| Discard after extraction | May encode legacy implementation details | |

**User's choice:** Keep permanently.

**Check:** "More questions about Invariant test strategy?" → **I'm ready for context**.

**Final gate:** "Which gray areas remain unclear?" → **I'm ready for context**.

---

## the agent's Discretion

- Exact collaborator method signatures and internal helper decomposition within the `PublishState` boundary.
- Exact contract method names and `AppServiceProvider` binding details.
- Which specific characterization scenarios make up the golden suite, provided both ARCH-04 invariants are explicitly covered.

## Deferred Ideas

None raised during discussion. Scope boundaries deferred to later phases were restated, not added:
`publish_progress` normalization and per-group fan-out (Phase 3), routing matrix and workspace-scope guard (Phase 4), `publish_driver` cutover flip (operational).
