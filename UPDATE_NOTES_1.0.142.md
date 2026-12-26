# FOODEX v1.0.142 — Final Arkan Live Convergence & First Real Customer Order

- Eliminates `SQLSTATE[HY090]` in FreeTDS `pdo_odbc_gnutls` CLI synchronization (`ArkanDirectSqlSource`).
- Scopes driver strategy cache per `PHP_SAPI` (`cli` vs `web`) and classifies `HY090` as `driver_query_compatibility`.
- Adds `foodex:arkan-cli-runtime-probe`, Production Go-Live Center (`G01`–`G20` gates), and `FOODEX-Production-GoLive-v1.0.142.json`.
- Runtime carry-forward from `deps-1.0.129`.
