# FOODEX 1.0.135 Update Notes

- **Target version:** `1.0.135` (minimum current version: `1.0.134`)
- **Arkan Runtime & HTTP Timeout Fix:** Moves background probes/syncs to `ArkanRuntimeOrchestrator` with atomic single-task lease, stale-run recovery, and circuit-breaker backoff; prevents `/admin/settings/arkan` HTTP timeouts via cached preview/reconciliation snapshots and async probe polling.
- **Centralized Maps & Performance Monitor:** Adds `/admin/system/maps` (encrypted provider keys, SSRF-safe testing, fallback & marker-only mode) and `/admin/system/performance` (sanitized SQL fingerprints, route p95 latency, queue/scheduler health).
- **Dashboard Caching & Mobile Artifact Mirror:** Adds `DashboardCacheService` with stampede locking and moves pending APK mirroring out of `sync` HTTP requests into `foodex:mobile-artifacts-sync`.
