# FOODEX 1.0.139 — ERP Integrity, Arkan Parity & Production Recovery — Release Notes

## Production release
- Dashboard/backend: `1.0.139`; Customer, Driver and Van apps: `1.0.139+139`.
- Moves `POST /admin/settings/arkan/corrective-resync` (`reconcile_now`, `execute`) to asynchronous execution via `ArkanRuntimeOrchestrator::tick()` and adds `GET /admin/settings/arkan/corrective-resync/{jobId}` status polling to eliminate shared-hosting HTTP Request Timeouts.
- Removes silent 250-row limits and 100-row truncation in `ArkanReconciliationService::compareStock()`, `comparePrices()`, and `compareCustomers()` using chunked queries (`chunk(500)`) while keeping Blade UI tables bounded.
- Fixes `ArkanParityEngineService::collectDiscrepancies()` stock field mapping (`source_qty`/`native_qty`), exports `pricing` discrepancies, distinguishes `null` native ledger balances (`missing_native_ledger`/`inconclusive`) from `0`, and resolves `git_sha` from release manifests.
