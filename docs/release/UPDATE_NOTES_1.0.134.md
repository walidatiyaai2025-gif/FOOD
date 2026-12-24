# FOODEX 1.0.134 — Autonomous Production Stabilization — Release Notes

## Highlights
- Dashboard/backend: `1.0.134`; Customer, Driver, and Van apps: `1.0.134+134`.
- **Automatic Shared-Hosting Execution**: `ArkanGateService::allowsSharedHostingCron()` and `ArkanSyncScheduleService` automatically route overdue and scheduled runs through `database` or bounded `sync` cron ticks without requiring Redis or manual cron-gate approval.
- **Non-Blocking Manual Sync & Classified Diagnostics**: `ArkanIntegrationController::sync()` enqueues persistent `arkan_sync_runs` (`ArkanManualSyncJob` / cron tick) instead of blocking HTTP requests, and `ArkanSyncCoordinator` persists classified `error_code` + sanitized `summary.failure` (`correlation_id`, `category`, `layer`, `sqlstate`, `effective_driver`, bilingual remediation).
- **Hardened ODBC/GnuTLS Runtime**: `ArkanLegacyTlsOdbcConfig` adds fingerprint-isolated directories, atomic `0600` config files, bounded `proc_open` subprocess query support with stdin-only credentials, and automatic cache invalidation on non-auth driver failures.
- **Performance & UI/Map Stabilization**: Adds composite indexes (`2026_12_24_100000`), configurable HTTPS map tile fallback (`FOODEX_MAP_FALLBACK_TILE_URL`), and responsive KPI/chart overflow fixes in `foodex-visualization.css`.
- Carries forward the verified `deps-1.0.129` dependency runtime cleanly across upgrades from `1.0.133`.
