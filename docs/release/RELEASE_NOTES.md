# FOODEX 1.0.134 — Autonomous Production Stabilization — Release Notes

## Production release
- Dashboard/backend: `1.0.134`; Customer, Driver and Van apps: `1.0.134+134`.
- Eliminates shared-hosting cron deadlocks, HTTP timeout on manual Arkan syncs, generic `sync_failed` error codes, missing map base-layer tiles, and KPI/chart wrapping/overflow regressions.
- Adds fingerprint-isolated FreeTDS/GnuTLS configuration & subprocess query support, composite database indexes, and `deps-1.0.129` runtime carry-forward.
