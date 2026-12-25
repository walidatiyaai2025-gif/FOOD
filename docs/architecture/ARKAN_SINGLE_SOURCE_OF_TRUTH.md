# Arkan Single Source of Truth Architecture (v1.0.140)

## Locked Owner Decision
- **ARKAN = Master Data Authority** for linked B2B wholesale data (selling prices, `Pkg1..Pkg5` prices & tiers, customer contract prices & discounts, original package costs, conversion factors, warehouse & van physical stock).
- **FOODEX = Synchronized Operational Platform** (orders, reservations, fulfillment, B2B VAN ONLY, B2C DRIVER ONLY, native B2C tenant isolation).
- **Conflict Resolution:** Validated Arkan data always wins. Local manual overrides of Arkan-managed prices and physical stock are blocked when runtime authority is active (`ArkanManagedProductGuard`).

## Key Invariants
1. **Pricing (`ArkanPriceAuthority` + `ArkanAdditiveMaterializer`):**
   - `ArkanAdditiveMaterializer::ensureProduct()` updates `store_products.price` when `price_authority_enabled` is enabled and `Pkg1Price5 > 0`.
   - `ArkanParityEngineService::executeApprovedResync()` synchronizes `store_products.price` from `arkan_price_observations` (`package_number = 1`, `tier_number = 5`).
2. **Physical Stock (`ArkanStockAuthority` + `ArkanCurrentStockSync` + `ArkanReconciliationService`):**
   - `dbo.wh_vw_ItemStock2Now` is the authoritative current stock source (`ItemID + StoreId + IsCarTrans`).
   - `ArkanStockAuthority::availableForWarehouse()` returns `max(0.0, (float) $current['saleable'])` directly from Arkan observations minus pending FOODEX reservations, without capping by stale local `inventories.quantity`.
   - Zero-stock unmapped observations (`quantity == 0` with no native `inventories` row) are classified as `zero_equivalent` rather than creating fake inventory rows.
3. **Accounting (`B2bAccountLedgerService`):**
   - `B2bAccountLedgerService::summary(..., allowInactiveAccount: true)` allows reconciliation to compute balances for linked inactive/archived B2B accounts without throwing `ModelNotFoundException`.
