# FOODEX / Arkan database discovery report

The Super Admin page **Settings Center → Arkan Integration → Database Discovery**
provides a downloadable \`FOODEX-Arkan-Database-Discovery.json\`.

## What it collects

- SQL Server user table names, schemas, column names, data types, nullability, identity and primary keys.
- Estimated table row counts from \`sys.partitions\` (these estimates are **not** exact counts).
- Foreign key relationships, indexed columns and unique-index attributes.
- Expected Arkan mapping table names and missing-source warnings.

**No rows are selected from customer, product, invoice, order, or payment tables.**
No customer records, raw values, DB hostname, IP address, usernames, tokens,
passwords or connection strings are intentionally placed in the exported report.
Table/column names can themselves disclose internal design: review before
sharing outside the organization.

## Permissions and safe operation

- \`SUPER_ADMIN\` only, login required, CSRF protection, POST-only, throttled.
- Only works after the separately controlled real-source-trial gate is approved.
- Supports both direct \`pdo_sqlsrv\` and HTTPS connector \`GET /v1/discovery\`.
- Trusted TLS and SQL Server **read-only** login are required. The connector's
  \`/v1/discovery\` also requires its standard bearer authentication.
- This tool is an inspection tool, **not** a data import, migration, stock
  authority, order-transfer mechanism, or a production approval.
- A SQL account with system catalog visibility may still lack access to business
  data: full integration eligibility needs a separate bounded read test.
- Database name verification alone does not authenticate a unique server
  identity. Validate approved server/network endpoint out of band.

## Limitations and release gates

The report covers the relational metadata exposed to the SQL account: user
tables, columns, primary keys, foreign keys and indexes. It does not infer
business rules from data rows. An absent foreign key does not mean no
application-level relationship. Estimates may be stale. If a source catalog
permission is denied, discovery fails safely; do not silently mark it complete.

To qualify the next dashboard release, run synthetic Laravel tests, PHP syntax,
Pint/PHPStan/security, Arabic/English localization, real-source read-only
acceptance and both Setup and Update ZIP install/upgrade/recovery tests.
Verify no credentials or private data enter GitHub or release packages.
