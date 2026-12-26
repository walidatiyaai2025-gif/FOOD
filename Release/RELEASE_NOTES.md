# FOODEX 1.0.143 — Release Synchronization Recovery — Release Notes

## Production release
- Dashboard/backend: `1.0.143`; Customer, Driver and Van apps: `1.0.143+143`.
- Backfills `docs/release/RELEASE_REGISTRY.json` (`1.0.139`–`1.0.142`) and `docs/release/UPDATE_NOTES_{version}.md` and makes `Synchronize Dashboard update through protected main` idempotent, retryable, and concurrency-safe.
- Carries forward all v1.0.142 Arkan HY090, CLI runtime probe, Single Source of Truth, Arabic integrity, and Production Go-Live Center (`G01`–`G20`) capabilities.
