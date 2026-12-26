# FOODEX 1.0.142 — Final Arkan Live Convergence & First Real Customer Order — Release Notes

## Production release
- Dashboard/backend: `1.0.142`; Customer, Driver and Van apps: `1.0.142+142`.
- Eliminates `SQLSTATE[HY090]` in FreeTDS `pdo_odbc_gnutls` CLI synchronization (`ArkanDirectSqlSource`) and scopes driver strategy caching per `PHP_SAPI` (`cli` vs `web`).
- Adds `foodex:arkan-cli-runtime-probe` and **Production Go-Live Center** (`G01`–`G20` gates) with downloadable `FOODEX-Production-GoLive-v1.0.142.json`.
