# FOODEX 1.0.154

Arkan warehouse authority fix: B2B staging/production use the configured Arkan warehouse (local fallback is testing-only), API B2B checkout reserves from and records that warehouse. Fixes zero B2B stock when APP_ENV=staging.
