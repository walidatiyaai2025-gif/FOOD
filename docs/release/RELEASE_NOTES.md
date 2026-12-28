# FOODEX 1.0.153 Release Notes

- B2B fulfillment prefers the Arkan-assigned responsible Driver and falls back to an eligible Van; simultaneous active Driver and Van assignments are rejected.
- B2B catalog and checkout require an explicitly mapped Arkan sales warehouse (`ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY`); no arbitrary warehouse fallback.
- Legacy invoice payments keep the invoice currency instead of assuming EGP.
- Update backups discover `mariadb-dump` when `mysqldump` is unavailable on cPanel hosts.
- No direct writes to Arkan are enabled.

# FOODEX 1.0.152 Release Notes

- Currency-aware Arkan reconciliation keeps EGP and USD balances separate and exposes per-currency evidence.
- Pending payments remain excluded from collected credits; no balancing entries are manufactured.
- Includes the merged Arkan reconciliation fix and the required release identity synchronization.

# FOODEX 1.0.151 — Final Arkan Convergence — Release Notes

## Production release
- Dashboard/backend: `1.0.151`; Customer, Driver and Van apps: `1.0.151+151`.
- Unblocks USD/EUR/SAR Arkan documents (`CurrencyId` `2/8/9`) with preserved exchange-rate provenance and base-EGP ledger aggregation.
- Eliminates float rounding drift (`bcadd`/`bcsub` 3-decimal arithmetic), scopes price reconciliation to B2B stores (`unpriced_equivalent` for `0` + `NULL`), and switches `ArkanReconciliationService` to indexed keyset pagination with non-blocking stale-snapshot Dashboard rendering.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting `1.0.141 .. 1.0.150 → 1.0.151`.
