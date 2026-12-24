# FOODEX 1.0.136 Update Notes

- **Target version:** `1.0.136` (minimum current version: `1.0.135`)
- **Arabic Encoding Fix:** Enforces `client charset = UTF-8` in FreeTDS (`ArkanLegacyTlsOdbcConfig`) and `PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8` in `ArkanDirectSqlSource`, preventing ISO-8859-1 `?` replacement.
- **Unicode Quarantine & Resumable Repair:** Adds `ArkanUnicodeIntegrityService` pre-materialization checks and `ArkanArabicRepairService` (scan, backup snapshot, bounded batch repair, pause/resume/cancel, sanitized JSON report) in `/admin/settings/arkan?tab=data_integrity`.
- **Reconciliation Timeout Elimination:** Renders `/admin/settings/arkan?tab=reconciliation` strictly from persisted/cached snapshots and executes heavy reconciliation via async background jobs (`POST /admin/settings/arkan/reconcile-async`).
