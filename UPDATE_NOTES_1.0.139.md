# FOODEX v1.0.139 — ERP Integrity, Arkan Parity & Production Recovery

## Summary
- **Async Corrective Resync (`POST /admin/settings/arkan/corrective-resync`):** Moved `reconcile_now` and `execute` off synchronous HTTP requests into `ArkanParityEngineService::enqueueCorrectiveResync()` processed inside `ArkanRuntimeOrchestrator::tick()`, with polling via `GET /admin/settings/arkan/corrective-resync/{jobId}`.
- **Full Dataset Parity Traversal:** Removed silent `250`-row limits and `100`-row slices in `ArkanReconciliationService::compareStock()`, `comparePrices()`, and `compareCustomers()`, using chunked queries (`chunk(500)`) while keeping Blade UI tables bounded to 100 rows.
- **Complete Discrepancy Export (`FOODEX-Arkan-Reconciliation.json`):**
  - Fixed stock discrepancy field mapping (`source_qty`/`native_qty` instead of `source_stock`/`native_stock`) and included `unmapped` stock entries.
  - Added full `pricing` discrepancy export from `priceComparison['rows']`.
  - Replaced blank `""` values for `null` native accounting balances with explicit `missing_native_ledger` / `native_ledger_error:*` / `inconclusive` diagnostics.
  - Resolved `git_sha` from `BUILD_INFO.json` / `FOODEX-Update.json` / `LATEST_RELEASE.json` on packaged shared-hosting deployments.
- **Runtime Carry-Forward:** Reuses `deps-1.0.129` vendor/lock baseline with zero Composer changes.
