# FOODEX 1.0.138 — Arkan Full Data Parity & Production Certification — Release Notes

## Production release
- Dashboard/backend: `1.0.138`; Customer, Driver and Van apps: `1.0.138+138`.
- Adds versioned `ArkanReportRegistry`, `ArkanParityEngineService` with persistent discrepancy lifecycle (`new`, `persistent`, `resolved`, `reopened`), machine-readable `FOODEX-Arkan-Reconciliation.json` export + schema, and Super Admin approved corrective resync.
- Preserves original `Pkg{N}Cost` (`source_cost`) on `product_selling_units` without recalculating carton costs from bag costs, enforces zero/missing price blocking in `ArkanPriceAuthority`, and replaces full-table PHP filtering in `ArkanPreviewController::customerLedger` with indexed SQL pagination.
