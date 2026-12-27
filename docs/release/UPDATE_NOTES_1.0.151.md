# FOODEX 1.0.151 Dashboard Update Notes

- **Foreign Currency Materialization**: Supports Arkan `CurrencyId` registry (`1=EGP, 2=USD, 8=EUR, 9=SAR`) with preserved document currency, `CurrencyRate`, and `base_currency=EGP` ledger aggregation, unblocking the 10 USD sales invoices and 3 USD purchase documents.
- **Deterministic BCMath Accounting**: Replaces float accumulation in `ArkanReconciliationService` and `B2bAccountLedgerService` with 3-decimal `bcadd`/`bcsub` arithmetic, eliminating `0.001–0.014` rounding drift.
- **Store-Scoped & Unpriced-Safe Pricing**: Scopes `comparePrices()` to each product's B2B store and marks `source_price=0` + `native_price=NULL` as `unpriced_equivalent` while keeping zero-priced checkout blocked.
- **Keyset Reconciliation & Non-Blocking Dashboard**: Replaces `OFFSET` chunking on `arkan_preview_rows` with indexed keyset pagination, removes synchronous `buildReport()` fallback from `ArkanIntegrationController::index()`, and preserves the last completed snapshot marked `stale` during refresh.
