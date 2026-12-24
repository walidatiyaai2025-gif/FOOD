# FOODEX 1.0.133 — Arkan Stabilization & Verified PDO_ODBC/GnuTLS SQL Server Integration — Release Notes

## Highlights
- Dashboard/backend: `1.0.133`; Customer, Driver, and Van apps: `1.0.133+133`.
- **Automatic Arkan Connection Strategy (`ArkanDirectSqlSource` + `ArkanLegacyTlsOdbcConfig`)**: Prefers encrypted `pdo_sqlsrv` when compatible and automatically falls back to environment-isolated `PDO_ODBC` + FreeTDS/GnuTLS (`TLS 1.0` + `min-verification-profile = low`, `encryption = require`) for SQL Server 2014 RTM endpoints without manual driver selection or disabling encryption.
- **Private Hosting Configuration**: Atomically generates credential-free `freetds.conf`, `odbc.ini`, and `gnutls-arkan.config` under `storage/app/private/arkan-odbc/` with restrictive permissions (`0700`/`0600`) and injection guards.
- **Diagnostics, Financial & Scheduler Safeguards (#4454)**: Integrates `ArkanOdbcDriverInventory`, `ArkanConnectionFailureClassifier` (preserving SQL 18456 auth rejection as non-TLS), `ArkanDecimal`, `ArkanOpeningBalanceDeduplicator`, `ArkanSecretRedactor`, `ArkanReadinessFingerprint`, and `ArkanCronFallbackPolicy`.
- Carries forward the verified `deps-1.0.129` dependency runtime cleanly across upgrades from `1.0.132`.
