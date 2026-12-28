# FOODEX 1.0.155 Release Notes

- Driver delivery adjustment at the door: delivered quantities (partial delivery) and final unit price for that order only, with a mandatory reason; invoice reissued and expected collection recalculated automatically.
- Invoices are visible to customers/B2B with a clear status (open, unpaid, partial, paid, pending Arkan approval, cancelled) and PDF download.
- Google Play workflow can now release the three apps to the Production track behind Environment approval.

# FOODEX 1.0.154 Release Notes

- Driver-first B2B fulfillment with Van fallback and an explicit Arkan warehouse mapping.
- Wholesale reservations remain held until Arkan posting is confirmed and synchronized.
- Currency-aware operational payment provenance and release identity synchronization.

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
