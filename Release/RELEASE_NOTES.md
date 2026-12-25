# FOODEX 1.0.140 — Arkan Single Source of Truth — Release Notes

## Production release
- Dashboard/backend: `1.0.140`; Customer, Driver and Van apps: `1.0.140+140`.
- Enforces **ARKAN = Master Data Authority** for linked B2B wholesale prices and physical stock (`ArkanPriceAuthority`, `ArkanStockAuthority`, `ArkanAdditiveMaterializer`, `ArkanManagedProductGuard`).
- Extends `ArkanParityEngineService::executeApprovedResync()` to apply validated Arkan prices and stock snapshots to `store_products` and `inventories` after backup creation.
- Classifies zero-stock unmapped observations as `zero_equivalent` and resolves inactive B2B account ledger summaries during reconciliation without `ModelNotFoundException`.
