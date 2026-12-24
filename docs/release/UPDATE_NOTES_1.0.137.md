# FOODEX 1.0.137 Update Notes

- **Target version:** `1.0.137` (minimum current version: `1.0.136`)
- **Async Arabic Data Repair:** Moves `scan()` and bounded batch repair (`processActiveRunBatch(50)`) into `ArkanRuntimeOrchestrator::tick()` so repairs continue automatically via Cron even when the browser is closed.
- **HTTP 429 & Timeout Prevention:** Renders `data_integrity` tab from cached scan snapshots, prevents duplicate active repair runs, adds `GET /admin/settings/arkan/arabic-repair/status` (`throttle:60,1`) separate from `POST /admin/settings/arkan/arabic-repair` (`throttle:10,1`), and handles `Retry-After` in bounded UI polling.
