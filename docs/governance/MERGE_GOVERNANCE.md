# FOODEX merge governance — CI-based merge authorization

Status: ACTIVE (owner-authorized, 2026-12-22, #4431 / PR #4432)

The repository owner has permanently authorized CI-based merge governance for `main`.
The active **FOODEX Main Protection** ruleset is the enforcement authority:

| Rule | Value |
|---|---|
| Required approving reviews | 0 |
| Code-owner approval | disabled |
| Approval of most recent push | disabled |
| Required status check | `required-ci-gate` (exact PR head) |
| Allowed merge method | squash |

## Worker rules

- A worker MUST NOT request or wait for independent human approval unless an actually enforced GitHub rule requires it. Check the live ruleset, not historical documents.
- A PR may be squash-merged by its owning worker once `required-ci-gate` and every applicable required child job are green on the **exact current head SHA** and GitHub reports the PR mergeable.
- Merge with `expectedHeadSha` set to the validated head so a later push cannot be merged unvalidated.
- Removing mandatory approval does **not** relax any other gate. Still mandatory: required CI, exact-head validation, branch protection, repository policy, security checks, signature/provenance verification, data-protection invariants and release acceptance (fresh install, Dashboard upgrade, recovery).
- Never bypass a failed or pending required check, never use admin override, never disable/skip/weaken tests to obtain green status.
- Production toggles (for example Arkan imports/synchronization) remain owner-gated and are unaffected by this policy.

This document supersedes any older plan or Issue text that describes mandatory independent review as a merge precondition for `main`. Domain-level business approvals inside the product (finance, AI safe actions, etc.) are unrelated and unchanged.
