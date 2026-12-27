# FOODEX 1.0.146 Dashboard Update Notes

- **Arkan Safe SQL Execution**: Adds `ArkanSafeReadQueryExecutor` for FreeTDS `pdo_odbc_gnutls` direct allowlisted reads + `pdo_sqlsrv` prepared statements, with `probeQueryCapability()` and bounded circuit breaker.
- **Arabic Recovery & Scheduler Drift**: Adds live Arkan record lookup fallback for `ArkanArabicRepairService` (covering product `37686`), stale cron path detection (`SchedulerRuntime`), and root `VERSION` drift reporting (`ArkanSystemDiagnosticService`).
- **Cumulative Upgrade**: Built over `v1.0.141` (`minimum_current_version: 1.0.141`) so both `1.0.141` and `1.0.145` upgrade directly to `1.0.146`.
