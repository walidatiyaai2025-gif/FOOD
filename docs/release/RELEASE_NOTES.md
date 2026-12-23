# FOODEX 1.0.132 — Arkan Production Integration Control Center — Release Notes

## Production release
- Dashboard/backend: `1.0.132`; Customer, Driver and Van apps: `1.0.132+132`.
- Introduces `ArkanGateService` and `ArkanReadinessService` to unblock production synchronization safely after live readiness checks and explicit Super Admin approval while preserving fail-closed defaults and `.env` kill-switches.
- Redesigns `/admin/settings/arkan` into a bilingual 10-tab Arkan Integration Control Center with 8-card KPI grid, toggle switches, 3-dot action menus, exact blocker/remediation diagnostics, and downloadable sanitized JSON/CSV diagnostic & reconciliation reports.
- Adds the 9-step idempotent `ArkanImportWizardService` with `arkan_import_wizard_runs` / `arkan_import_wizard_items` checkpoint tables, Pause/Resume/Retry Failed, and concurrency locks.
- Completes `wh_ItemGroups`/`wh_ItemSubGroups` category sync, `ArkanConnectorSource` retry/backoff + all-table primary-key support, `bcmath` 3-decimal financial/stock/price reconciliation with opening-balance double-count checks, and `ArkanRepresentativeScopeService` rep-customer isolation.
- Carries forward the verified v1.0.129 dependency runtime across supported v1.0.129–v1.0.131 upgrades without overwriting vendor, storage, or environment files.
