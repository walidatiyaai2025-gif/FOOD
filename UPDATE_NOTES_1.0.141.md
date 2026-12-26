# FOODEX v1.0.141 — Arkan Production Recovery, Autonomous Diagnostics & Synchronization Reliability

- Fixes `last_run_id = NULL` and `sync_failed`/`unknown` masking in `ArkanSyncCoordinator` & `ArkanScheduledSyncJob`.
- Fixes `Call to a member function first() on array` in `arkan-reconciliation.blade.php`.
- Adds permanent Diagnostic Center (`/admin/settings/arkan/diagnostics`) with async full diagnostics, allowlisted safe Repair Center, and `FOODEX-System-Diagnostics-v1.0.141.json`.
- Runtime carry-forward from `deps-1.0.129`.
