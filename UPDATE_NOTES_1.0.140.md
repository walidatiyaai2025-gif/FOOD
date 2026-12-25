# FOODEX v1.0.140 — Arkan Single Source of Truth

- Enforces Arkan as Master Data Authority for linked B2B wholesale prices and physical stock.
- Applies validated Arkan price and stock snapshots during Super Admin approved corrective resync (`executeApprovedResync`).
- Classifies zero-stock unmapped observations as `zero_equivalent` and fixes `ModelNotFoundException` on inactive B2B account reconciliation.
- Runtime carry-forward from `deps-1.0.129`.
