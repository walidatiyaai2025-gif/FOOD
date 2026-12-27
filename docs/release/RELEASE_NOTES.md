# FOODEX 1.0.149 — Final Arkan Parity & Corrective Resync — Release Notes

## Production release
- Dashboard/backend: `1.0.149`; Customer, Driver and Van apps: `1.0.149+149`.
- Resolves Arkan pricing parity (including zero-priced SSOT items and missing `store_products` rows), physical stock parity (preserving FOODEX `reserved_quantity`), and document-level customer ledger reconciliation / opening-balance deduplication.
- Automatically queues a backed-up corrective resync during post-update convergence and executes it in `ArkanRuntimeOrchestrator::tick()` with fresh post-repair reconciliation.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting `1.0.141 / 1.0.145 / 1.0.146 / 1.0.147 / 1.0.148 → 1.0.149`.
