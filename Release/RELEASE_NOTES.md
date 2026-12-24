# FOODEX 1.0.135 — Autonomous Production Performance & Runtime Stabilization — Release Notes

## Production release
- Dashboard/backend: `1.0.135`; Customer, Driver and Van apps: `1.0.135+135`.
- Consolidates Arkan background execution under `ArkanRuntimeOrchestrator` (single-task atomic lease, stale-run recovery, circuit-breaker backoff, non-blocking async probe endpoints).
- Adds Centralized Maps & Location Services (`/admin/system/maps`) with encrypted API keys, SSRF-safe HTTPS validation, automatic fallback, and marker-only mode.
- Adds Production Performance Profiler (`/admin/system/performance`), `DashboardCacheService` with atomic stampede locks, and non-blocking `MobileReleaseArtifactMirror` Cron recovery.
