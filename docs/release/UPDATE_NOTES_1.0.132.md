# FOODEX 1.0.132 — Arkan Production Integration Control Center — Release Notes

## Highlights
- Dashboard/backend: `1.0.132`; Customer, Driver, and Van apps: `1.0.132+132`.
- **Production Gate Fix**: Replaces the permanent `.env` production deadlock with `ArkanGateService` — fail-closed by default with explicit emergency `.env` kill-switch support, unlocked via Super Admin readiness certification after live checks pass.
- **Real Readiness Diagnostics (`ArkanReadinessService`)**: Checks PHP drivers (`pdo_sqlsrv`, `sqlsrv`, `curl`, `bcmath`, `openssl`), TLS configuration, latency, authentication, SQL permissions, required tables & `dbo.wh_vw_ItemStock2Now` view columns, queue availability (Redis or shared-hosting cron fallback), and scheduler heartbeat.
- **10-Tab Arkan Control Center (AR/EN, RTL/LTR, Tajawal)**: Overview, Connection Settings, Initial Import Wizard, Periodic Sync, Reconciliation, Customers & Accounts, Products/Prices/Stock, Representatives, Reports & Logs, and Advanced Settings — featuring 8-column KPI grid, toggle switches, 3-dot action menus, and sanitized JSON/CSV diagnostic exports.
- **9-Step Initial Import Wizard (`ArkanImportWizardService`)**: Connection Check -> Source Discovery -> Data Preview -> Mapping -> Validation -> Backup -> Additive Import -> Reconciliation -> Finish with Pause/Resume/Retry/Checkpoints and concurrency lock.
- **Categories, Decimal Reconciliation & Rep Scope**: Adds `wh_ItemGroups`/`wh_ItemSubGroups` category materialization, `bcmath` 3-decimal reconciliation with opening-balance double-count detection, stock & price variance views, `ArkanConnectorSource` retry/backoff + full table allowlist, and `ArkanRepresentativeScopeService` customer isolation.
- Preserves B2B VAN ONLY / B2C DRIVER ONLY fulfillment rules, Type-50 sales orders, historical dispatch protection, and v1.0.129 dependency runtime carry-forward.
