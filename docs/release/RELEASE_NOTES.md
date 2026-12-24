# FOODEX 1.0.136 — Arabic Data Integrity & Reconciliation Recovery — Release Notes

## Production release
- Dashboard/backend: `1.0.136`; Customer, Driver and Van apps: `1.0.136+136`.
- Fixes Arabic question-mark corruption by enforcing `client charset = UTF-8` in FreeTDS (`freetds.conf`) and `ClientCharset = UTF-8` in unixODBC (`odbc.ini`), plus `PDO::SQLSRV_ATTR_ENCODING = UTF-8`.
- Adds `ArkanUnicodeIntegrityService` quarantine before materialization and a resumable, backup-first `ArkanArabicRepairService` workflow under `Settings → Arkan → Data Integrity & Arabic Repair`.
- Eliminates `/admin/settings/arkan?tab=reconciliation` HTTP Request Timeout by serving persisted snapshots (`reconciliation.snapshot.{env}`) and moving reconciliation execution to `ArkanRuntimeOrchestrator` async background jobs.
