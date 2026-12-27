# FOODEX 1.0.151 — Final Arkan Convergence — Release Notes

## Production release
- Dashboard/backend: `1.0.151`; Customer, Driver and Van apps: `1.0.151+151`.
- Unblocks USD/EUR/SAR Arkan documents (`CurrencyId` `2/8/9`) with preserved exchange-rate provenance and base-EGP ledger aggregation.
- Eliminates float rounding drift (`bcadd`/`bcsub` 3-decimal arithmetic), scopes price reconciliation to B2B stores (`unpriced_equivalent` for `0` + `NULL`), and switches `ArkanReconciliationService` to indexed keyset pagination with non-blocking stale-snapshot Dashboard rendering.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting `1.0.141 .. 1.0.150 → 1.0.151`.
