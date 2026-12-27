# FOODEX 1.0.149 Dashboard Update Notes

- **Final Arkan Parity Engine & Corrective Resync**: Resolves pricing mismatches (including zero-priced SSOT items and missing `store_products` rows), syncs physical `inventories.quantity` from `wh_vw_ItemStock2Now` while preserving `reserved_quantity`, and performs document-level accounting reconciliation & `opening_balance` deduplication.
- **Automatic Post-Update Corrective Resync**: Automatically queues a backed-up full corrective resync on upgrade convergence and executes it via `ArkanRuntimeOrchestrator::tick()` with fresh post-repair reconciliation.
- **Scheduled Live Stock & Operational Materialization**: Runs bounded operational ledger/invoice materialization and periodic current-stock materialization inside the shared-hosting Cron orchestrator.
