# FOODEX 1.0.133 — Arkan Stabilization & Verified PDO_ODBC/GnuTLS Integration — Release Notes

## Production release
- Dashboard/backend: `1.0.133`; Customer, Driver and Van apps: `1.0.133+133`.
- Adds automatic `pdo_sqlsrv` / `PDO_ODBC` FreeTDS+GnuTLS strategy resolution (`ArkanLegacyTlsOdbcConfig`, `ArkanDirectSqlSource`) with private atomic INI/crypto-policy generation, fingerprint caching, and strict SQL 18456 vs TLS failure separation.
- Completes #4454 stabilization safeguards (`ArkanOdbcDriverInventory`, `ArkanConnectionFailureClassifier`, `ArkanDecimal`, `ArkanOpeningBalanceDeduplicator`, `ArkanSecretRedactor`, `ArkanReadinessFingerprint`, `ArkanCronFallbackPolicy`).
- Carries forward the signed `deps-1.0.129` dependency runtime across supported upgrades without overwriting `.env`, `storage/`, or `vendor/`.
