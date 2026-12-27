# FOODEX 1.0.146 — Arkan Production Recovery & Parity — Release Notes

## Production release
- Dashboard/backend: `1.0.146`; Customer, Driver and Van apps: `1.0.146+146`.
- Fixes FreeTDS `SQLSTATE[HY090]` across all `ArkanDirectSqlSource` query paths via `ArkanSafeReadQueryExecutor` with query capability probing and circuit breaker.
- Adds live source fallback and dry-run diff preview in `ArkanArabicRepairService`, stale cron path detection in `SchedulerRuntime`, and root `VERSION` drift detection in `ArkanSystemDiagnosticService`.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting direct `1.0.141 → 1.0.146` and `1.0.145 → 1.0.146` upgrades.
