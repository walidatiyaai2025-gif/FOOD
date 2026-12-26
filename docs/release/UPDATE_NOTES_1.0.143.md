# FOODEX v1.0.143 — Release Synchronization Recovery & Verified v1.0.142+ Parity

- Backfills `docs/release/RELEASE_REGISTRY.json` (`1.0.139`–`1.0.142`) and places `UPDATE_NOTES_{version}.md` under `docs/release/` so `Synchronize Dashboard update through protected main` passes end-to-end.
- Makes `release-factory.yml` release-sync idempotent, retryable, and concurrency-safe.
- Carries forward all v1.0.142 Arkan HY090, CLI runtime probe, Single Source of Truth, Arabic integrity, and Production Go-Live Center (`G01`–`G20`) capabilities.
