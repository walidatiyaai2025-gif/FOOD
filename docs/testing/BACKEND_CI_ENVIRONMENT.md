# Backend CI Environment Contract

## Purpose

Backend feature tests must run in the deterministic non-production profile. They must never depend on a live Arkan warehouse mapping or production-only environment values.

## Required CI settings

The reusable backend workflow must set these variables on the full test job:

- `APP_ENV=testing`
- `ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY=` (empty)
- `DB_CONNECTION=sqlite` and `DB_DATABASE=database/database.sqlite` for the SQLite test steps

The MySQL/Redis acceptance job keeps `APP_ENV=testing` as well and uses its disposable service credentials.

## Why this is required

If `APP_ENV` is omitted, Laravel can load the local/default profile. The Arkan warehouse guard then correctly treats the request as a production-like request and throws:

`ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY must be configured before B2B catalog or checkout.`

That is a CI configuration error, not a product failure. Do not weaken the production guard or add a fake warehouse key to production examples to fix it.

## Production rule

Production must remain fail-closed:

1. Configure an approved `ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY`.
2. Verify the `wh_Stores` mapping is unique and points to the approved sales warehouse.
3. Never use the test fallback outside a non-production environment.

## Required pre-merge checks

Before merging backend changes:

1. Check `.github/workflows/backend-ci.yml` contains the test-job environment contract above.
2. Run backend syntax/lint/static analysis.
3. Run the focused tests and the full backend suite.
4. Confirm Release Validation, Repository Policy, and Required CI Gate are all green on the same commit.

This document is the canonical troubleshooting note for the repeated CI warehouse-mapping failure.
