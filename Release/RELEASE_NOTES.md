# FOODEX 1.0.147 — Live Arkan Sync & Final Production Convergence — Release Notes

## Production release
- Dashboard/backend: `1.0.147`; Customer, Driver and Van apps: `1.0.147+147`.
- Permanently integrates FreeTDS `HY090`, `BIGINT` `YYYYMMDDHHMMSS` `HY019`/`8115`, and `SQLSTATE[24000]` cursor cleanup (`closeCursor()`).
- Enforces exclusive `wh_Cars` / `wh_Stores` identity without cross-namespace fallback.
- Adds automatic post-update convergence (`ArkanPostUpdateConvergenceService`) for shared-hosting `queue=sync`, managed scheduler path, and 1-minute delta polling.
- Cumulative update (`minimum_current_version: 1.0.141`) supporting `1.0.141 / 1.0.145 / 1.0.146 → 1.0.147`.
