# FOODEX 1.0.131 — Arkan production convergence & fleet map recovery — Release Notes

## Production convergence release
- Dashboard/backend: `1.0.131`; Customer, Driver and Van apps: `1.0.131+131`.
- Completes Arkan products, packages (`PKG1..PKG5`), SKUs, barcodes, tiers (`wh_PriceTypes`), customer item pricing (`wh_CustomerItemsPrice`), warehouses (`wh_Stores` / `wh_Cars`), and live `wh_vw_ItemStock2Now` stock authority.
- Completes B2B customer `CreditLimit` and `PriceID` sync, portable ledger reconciliation (`wh_TransHeader`, `wh_PrTrans`, `gl_*`, native `B2bAccountLedgerService`), and customer ledger comparison views.
- Adds Arkan `TransType = 50` open sales order materialization, representative-to-driver contact/password verification workflow, historical imported order dispatch protection, and blocked outbound customer/order outbox guards.
- Adds resumable snapshot checkpoints, retries, pause/resume Super Admin controls, scoped TLS `TrustServerCertificate` warning/opt-in, and centralized fleet map tile provider handling with graceful degradation.
- Carries forward the verified v1.0.129 dependency runtime across supported v1.0.129 and v1.0.130 upgrades without overwriting vendor, storage, or environment files.
