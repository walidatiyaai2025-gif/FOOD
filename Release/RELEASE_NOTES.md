# FOODEX 1.0.141 — Arkan Production Recovery, Autonomous Diagnostics & Synchronization Reliability — Release Notes

## Production release
- Dashboard/backend: `1.0.141`; Customer, Driver and Van apps: `1.0.141+141`.
- Fixes `ArkanSyncCoordinator::run()` and `ArkanScheduledSyncJob` so preflight and probe failures always persist `last_run_id`, structured failure category, SQLSTATE, stage, and remediation.
- Fixes `Call to a member function first() on array` in `arkan-reconciliation.blade.php`.
- Adds permanent **Diagnostic Center** (`/admin/settings/arkan/diagnostics`) with 13 tabs, 8 KPI cards, async Full System Diagnostics, safe allowlisted Repair Center, and `FOODEX-System-Diagnostics-v1.0.141.json` export.
