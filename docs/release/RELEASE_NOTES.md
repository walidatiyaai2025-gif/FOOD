# FOODEX 1.0.137 — Async Arabic Data Repair & HTTP 429 Recovery — Release Notes

## Production release
- Dashboard/backend: `1.0.137`; Customer, Driver and Van apps: `1.0.137+137`.
- Eliminates HTTP 429 and synchronous execution bottlenecks on `/admin/settings/arkan/arabic-repair` by moving `scan()` and `processNextBatch()` out of HTTP requests into `ArkanRuntimeOrchestrator` Cron ticks.
- Renders cached scan snapshots on `/admin/settings/arkan?tab=data_integrity`, separates read-only status polling (`throttle:60,1` at `/admin/settings/arkan/arabic-repair/status`) from mutation requests (`throttle:10,1`), and adds bounded polling with `Retry-After` backoff and duplicate-submit locking.
