## 1.0.152 - Currency-Aware Arkan Reconciliation (#4502, #4504)

- Compare Arkan and native FOODEX accounting balances separately by approved currency (EGP and USD), so foreign-currency documents are not treated as zero or mixed into EGP.
- Preserve pending-payment exclusion and expose per-currency evidence in the reconciliation report without creating balancing entries.
- Keep unsupported currencies out of certified parity and retain evidence-based discrepancy reporting.
- Dashboard-only cumulative release over v1.0.141; mobile app versions are carried forward unchanged.

## 1.0.151 - Final Arkan Convergence (#4470)

- Support Arkan currency registry (`0/1=EGP, 2=USD, 8=EUR, 9=SAR`) in `ArkanOperationalSync` with historical `CurrencyRate`/`TotalCurrency` provenance, retry `currency_not_confirmed` jobs idempotently, and aggregate `base_currency=EGP`-backed multi-currency ledgers safely in `B2bAccountLedgerService`.
- Replace float accumulation with deterministic 3-decimal `bcadd`/`bcsub` arithmetic in `ArkanReconciliationService` and `B2bAccountLedgerService`.
- Scope `ArkanReconciliationService::comparePrices()` to B2B `catalogs.store_id` and classify `source_price=0` + `native_price=NULL` as `unpriced_equivalent` while preserving checkout blocks.
- Replace `OFFSET` `chunk(500)` scans in `ArkanReconciliationService` with indexed keyset pagination, preserve last completed snapshots marked `stale` during invalidation, and remove synchronous `buildReport()` fallback from `ArkanIntegrationController::index()`.
- Build `1.0.151` cumulatively over `v1.0.141` (`minimum_current_version: 1.0.141`) supporting `1.0.141 .. 1.0.150 → 1.0.151`.

## 1.0.150 - Arkan memory and stale job recovery (#4470)

- Bound mapping metadata processing and recover stale corrective resync jobs (#4497).
- Production reconciliation and upgrade acceptance remain pending.

## 1.0.149 - Final Arkan Parity & Corrective Resync (#4470)

- Resolve pricing mismatches in `ArkanParityEngineService::applyAuthoritativeArkanSnapshots()` and `ArkanAdditiveMaterializer::product()` (including zero-priced SSOT items blocked by `ArkanPriceAuthority` at checkout and missing `store_products` rows).
- Sync physical stock (`inventories.quantity`) from `arkan_current_stock_preview` while preserving `inventories.reserved_quantity`, and run periodic current-stock & bounded operational materialization inside `ArkanRuntimeOrchestrator::tick()`.
- Perform document-level accounting reconciliation (`ArkanOperationalSync` drain, duplicate legacy ledger reference cleanup, opening-balance double-count deduplication, and `b2b_accounts.credit_limit` sync) with backup snapshots and automatic post-repair reconciliation.
- Automatically queue a backed-up full corrective resync inside `ArkanPostUpdateConvergenceService::converge()` for execution by the Cron orchestrator.
- Build `1.0.149` cumulatively over `v1.0.141` (`minimum_current_version: 1.0.141`) supporting `1.0.141 / 1.0.145 / 1.0.146 / 1.0.147 / 1.0.148 → 1.0.149`.

## 1.0.148 - Self-Healing Post-Update Convergence & Admin Safe Repair (#4470)

- Invoke `ArkanPostUpdateConvergenceService::ensureConvergedForCurrentVersion()` automatically inside `ArkanRuntimeOrchestrator::tick()` (fresh CLI Cron process), bypassing the web updater's in-memory old `LaravelUpdateRuntime` class.
- Add `'post_update_convergence'` to `ArkanSystemDiagnosticService::SAFE_REPAIR_ALLOWLIST` for one-click Admin UI recovery without SSH or terminal.
- Preserve explicit owner approval (never fabricate approval by picking an arbitrary `SUPER_ADMIN`, respect manual pause and revocation) and record `status` (`completed`/`failed`) with 2-minute bounded retry backoff.
- Build `1.0.148` cumulatively over `v1.0.141` (`minimum_current_version: 1.0.141`) supporting `1.0.141 / 1.0.145 / 1.0.146 / 1.0.147 → 1.0.148`.

## 1.0.147 - Live Arkan Sync & Final Production Convergence (#4470)

- Close and unset all `PDOStatement` cursors after fetches in `ArkanSafeReadQueryExecutor` and `ArkanDirectSqlSource` to prevent FreeTDS `SQLSTATE[24000]` invalid cursor state errors.
- Enforce exclusive `wh_Cars` (`IsCarTrans = 1`) vs `wh_Stores` (`IsCarTrans = 0`) identity in `ArkanCurrentStockSync` and `ArkanOperationalSync::warehouse()` and reject ambiguous or missing locations.
- Add `ArkanPostUpdateConvergenceService` invoked automatically in `LaravelUpdateRuntime::rebuildCaches()` to preserve credentials/mappings, record cPanel `queue=sync` / PHP CLI / root path state, clear stale driver caches, and align enabled `customers`/`products` schedules to 1-minute delta polling.
- Build `1.0.147` cumulatively over `v1.0.141` (`minimum_current_version: 1.0.141`) supporting direct `1.0.141 / 1.0.145 / 1.0.146 → 1.0.147` upgrades.

## 1.0.146 - Arkan Production Recovery & Parity (#4470)

- Introduce centralized driver-aware `ArkanSafeReadQueryExecutor` routing `pdo_odbc_gnutls` (FreeTDS) through strictly allowlisted direct SELECTs with typed integer bounds and canonical datetime literals while retaining parameterized prepared statements on `pdo_sqlsrv`, plus `probeQueryCapability()` and a 3-failure circuit breaker.
- Enhance `ArkanConnectionFailureClassifier` to accept `Throwable` directly and accurately classify `HY090` (`driver_query_compatibility`) vs `08001` (`tls`).
- Add live `wh_Items` / source fallback and `dryRun()` diff preview to `ArkanArabicRepairService` (covering product `37686` and all 54 corrupted candidates).
- Add stale cron path inspection (`vanfoodex.50sols.com` vs `foodex.50sols.com`), safe repair preview/apply to `SchedulerRuntime`, and root `VERSION` drift detection to `ArkanSystemDiagnosticService`.
- Build `1.0.146` cumulatively from `v1.0.141` (`minimum_current_version: 1.0.141`) supporting direct `1.0.141 → 1.0.146` and `1.0.145 → 1.0.146` upgrades.

## 1.0.145 - Cumulative Production Upgrade (141 → 145) & Release Sync Fix (#4470)

- Build `1.0.145` cumulatively against `v1.0.141` (`minimum_current_version: 1.0.141`) so production `v1.0.141` upgrades directly to `v1.0.145` without installing `142`, `143`, or `144`.
- Register `1.0.144` in `RELEASE_REGISTRY.json` (`RECOVERY_139_144`) and fix `release-factory.yml` cumulative/bot-PR-permission handling.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.145+145` with `deps-1.0.129` runtime carry-forward.

## 1.0.144 - Verified Release Registry Catch-up & Synchronized Delivery (#4470)

- Recover `docs/release/RELEASE_REGISTRY.json` through `1.0.143` via verified `RECOVERY_139_143` digests and source commits in `.github/scripts/release-registry.js`.
- Promote synchronized release `1.0.144+144` with `deps-1.0.129` runtime carry-forward and verified `1.0.143 → 1.0.144` upgrade gate.

## 1.0.143 - Release Synchronization Recovery (#4470)

- Backfill `docs/release/RELEASE_REGISTRY.json` (`1.0.139`–`1.0.142`) and `docs/release/UPDATE_NOTES_{version}.md` so `Synchronize Dashboard update through protected main` passes end-to-end.
- Make `release-factory.yml` Dashboard update synchronization idempotent, retryable, and concurrency-safe.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.143+143` with `deps-1.0.129` runtime carry-forward.

## 1.0.142 - Final Arkan Live Convergence & First Real Customer Order (#4470)

- Fix `SQLSTATE[HY090]` (`[FreeTDS][SQL Server]Invalid string or buffer length` at `ArkanDirectSqlSource.php:129`) by routing `pdo_odbc_gnutls` read-only queries (`page`, `changes`, `streamSnapshot`, `inspectReadiness`) through allowlisted identifiers and typed integer/timestamp literals instead of FreeTDS `SQLBindParameter`/`SQLExecute`, and binding `PDO::PARAM_INT` on `pdo_sqlsrv`.
- Scope driver strategy cache by `PHP_SAPI` (`cli` vs `web`) and classify `HY090` as non-retryable `driver_query_compatibility`.
- Add `foodex:arkan-cli-runtime-probe`, **Test Actual CLI Synchronization Runtime** button, **Production Go-Live Center** tab (`G01`–`G20` gates), and `FOODEX-Production-GoLive-v1.0.142.json` export.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.142+142` with `deps-1.0.129` runtime carry-forward.

## 1.0.141 - Arkan Production Recovery, Autonomous Diagnostics & Synchronization Reliability (#4470)

- Fix `ArkanSyncCoordinator::run()` and `ArkanScheduledSyncJob::handle()` so preflight/probe failures record structured `arkan_sync_runs` rows (`last_run_id` populated, `correlation_id`, `stage`, `sqlstate`, `PHP_SAPI`, localized remediation) instead of failing with `last_run_id = NULL` and generic `sync_failed`/`unknown`.
- Fix `Call to a member function first() on array` in `arkan-reconciliation.blade.php` using `collect($rows)->first()`.
- Add permanent **Diagnostic Center** (`/admin/settings/arkan/diagnostics`) with 13 tabs, 8 KPI cards, async `Run Full Diagnostics`, per-domain read-only tests, allowlisted **Repair Center**, and downloadable `FOODEX-System-Diagnostics-v1.0.141.json`.
- Separate `scanned_rows` from `processed` candidates in `ArkanArabicRepairService::processNextBatch()`.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.141+141` with `deps-1.0.129` runtime carry-forward.

## 1.0.140 - Arkan Single Source of Truth (#4470)

- Lock Arkan as Master Data Authority for B2B wholesale prices (`ArkanPriceAuthority`, `ArkanAdditiveMaterializer`) and physical stock (`ArkanStockAuthority`, `ArkanCurrentStockSync`), removing stale native inventory caps and `config('arkan.allow_runtime_authority')` guard bypasses.
- Update `ArkanParityEngineService::executeApprovedResync()` to synchronize `store_products.price` and `inventories.quantity` from validated Arkan observations (`arkan_price_observations`, `arkan_current_stock_preview`) after creating a backup snapshot.
- Classify zero-stock unmapped observations (`quantity == 0`) as `zero_equivalent` in `ArkanReconciliationService::compareStock()` without fabricating inventory rows, and add `allowInactiveAccount: true` in `B2bAccountLedgerService::summary()` for reconciliation accuracy.
- Add `ARKAN_SINGLE_SOURCE_OF_TRUTH.md`, `Sync Prices` / `Sync Stock` / `Master Data Authority: ARKAN` Control Center indicators, and `ArkanSingleSourceOfTruthV140Test`.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.140+140` with `deps-1.0.129` runtime carry-forward.

## 1.0.139 - ERP Integrity, Arkan Parity & Production Recovery (#4470, #4473)

- Move `POST /admin/settings/arkan/corrective-resync` (`reconcile_now`, `execute`) to asynchronous execution via `ArkanRuntimeOrchestrator::tick()` and add `GET /admin/settings/arkan/corrective-resync/{jobId}` status polling to eliminate shared-hosting HTTP Request Timeouts.
- Remove silent 250-row caps and 100-row truncation in `ArkanReconciliationService::compareStock()`, `comparePrices()`, and `compareCustomers()` using chunked queries while keeping Blade UI tables bounded.
- Fix `ArkanParityEngineService::collectDiscrepancies()` stock field mapping (`source_qty`/`native_qty`), export `pricing` discrepancies, distinguish `null` native ledger balances (`missing_native_ledger`/`inconclusive`) from `0`, and resolve `git_sha` from release manifests.
- Add `ArkanParityRecoveryV139Test` regression suite and synchronize `VERSION` and Customer/Driver/Van apps to `1.0.139+139` with `deps-1.0.129` runtime carry-forward.

## 1.0.138 - Arkan Full Data Parity & Production Certification (#4470)

- Add versioned `ArkanReportRegistry`, `ArkanParityEngineService` (persistent discrepancy lifecycle `new`/`persistent`/`resolved`/`reopened`), `FOODEX-Arkan-Reconciliation.json` export + JSON schema, and approved corrective resync.
- Preserve original `Pkg{N}Cost` (`source_cost`) on `product_selling_units`, block unintended zero/missing prices in `ArkanPriceAuthority`, and add indexed SQL pagination in `ArkanPreviewController::customerLedger`.
- Add owner acceptance fixtures (Product 336, Product 2 cost preservation, stock carton/remainder fixtures, Customer 46 statement) in `ArkanFullParityV138Test`.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.138+138` with `deps-1.0.129` runtime carry-forward.

## 1.0.137 - Async Arabic Data Repair & HTTP 429 Recovery

- Move Arabic data scan and bounded repair batch processing out of HTTP requests into `ArkanRuntimeOrchestrator::tick()` (`QUEUE_CONNECTION=sync` / Cron-safe).
- Serve cached scan results on `/admin/settings/arkan?tab=data_integrity`, separate `GET /admin/settings/arkan/arabic-repair/status` (`throttle:60,1`) from `POST` mutations (`throttle:10,1`), and add bounded UI polling with `Retry-After` handling.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.137+137` with `deps-1.0.129` runtime carry-forward.

## 1.0.136 - Arabic Data Integrity & Reconciliation Recovery

- Enforce `client charset = UTF-8` in FreeTDS (`freetds.conf`) and `ClientCharset = UTF-8` in unixODBC (`odbc.ini`) plus `PDO::SQLSRV_ATTR_ENCODING` UTF-8 to eliminate Arabic question-mark corruption.
- Add `ArkanUnicodeIntegrityService` quarantine before materialization and `ArkanArabicRepairService` resumable backup-first repair workflow in `/admin/settings/arkan?tab=data_integrity`.
- Eliminate `/admin/settings/arkan?tab=reconciliation` HTTP Request Timeout by serving persisted snapshots and dispatching async background reconciliation via `ArkanRuntimeOrchestrator`.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.136+136` with `deps-1.0.129` runtime carry-forward.

## 1.0.135 - Autonomous Production Performance & Runtime Stabilization

- Consolidate Arkan background execution under `ArkanRuntimeOrchestrator` (single-task atomic lease, stale-run recovery, circuit-breaker backoff, and non-blocking async probe endpoints).
- Eliminate `/admin/settings/arkan` HTTP timeouts via cached preview/reconciliation snapshots and async status polling.
- Add Centralized Maps & Location Services (`/admin/system/maps`) with encrypted provider keys, SSRF-safe validation, automatic fallback, and marker-only resilience.
- Add Production Performance Profiler (`/admin/system/performance`), `DashboardCacheService` with atomic stampede protection, and non-blocking `MobileReleaseArtifactMirror` Cron sync.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.135+135` with `deps-1.0.129` runtime carry-forward.

## 1.0.134 - Autonomous Production Stabilization

- Enable automatic shared-hosting cron/database queue routing without requiring Redis or manual cron approval (`ArkanGateService`, `ArkanSyncScheduleService`).
- Convert manual Arkan synchronization to non-blocking persistent queued runs (`ArkanManualSyncJob` / `foodex:arkan-cron-tick`) and persist classified sanitized failure diagnostics (`correlation_id`, `category`, `sqlstate`, `effective_driver`).
- Isolate `ArkanLegacyTlsOdbcConfig` by environment+fingerprint, add `proc_open` stdin-credentialed subprocess query helper, and invalidate stale driver strategy cache on non-auth failures.
- Add composite database performance indexes (`2026_12_24_100000`), configurable HTTPS map tile fallback, and KPI/chart overflow fixes.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.134+134` with `deps-1.0.129` runtime carry-forward.

## 1.0.133 - Arkan Stabilization & Verified PDO_ODBC/GnuTLS SQL Server Integration (#4454)

- Add automatic `pdo_sqlsrv` -> `PDO_ODBC` FreeTDS/GnuTLS connection strategy resolution (`ArkanLegacyTlsOdbcConfig`, `ArkanDirectSqlSource`) with private atomic configuration generation under `storage/app/private/arkan-odbc/`.
- Keep SQL Server 18456 authentication rejections distinct from TLS failures and cache winning strategies per configuration fingerprint.
- Complete #4454 diagnostics, decimal safeguards, opening-balance deduplication, secret redaction, readiness fingerprints, and shared-hosting cron fallback policy.
- Synchronize `VERSION` and Customer/Driver/Van apps to `1.0.133+133` with `deps-1.0.129` runtime carry-forward.

## 1.0.132 - Arkan Production Integration Control Center

- Fix Production Gate deadlock via `ArkanGateService` with fail-closed defaults, `.env` emergency kill-switches, and explicit Super Admin readiness certification.
- Add `ArkanReadinessService` checking PHP drivers, TLS, latency, SQL permissions, required tables, `dbo.wh_vw_ItemStock2Now` columns, queue availability, and scheduler heartbeat.
- Redesign `/admin/settings/arkan` into a bilingual (AR/EN, RTL/LTR, Tajawal) 10-tab Control Center with 8-column KPI grid, toggle switches, 3-dot action menus, and sanitized JSON/CSV diagnostic exports.
- Add 9-step resumable `ArkanImportWizardService` with checkpoint migration, Pause/Resume/Retry Failed, concurrency locking, and entity preview counts.
- Complete `wh_ItemGroups`/`wh_ItemSubGroups` category sync, `ArkanConnectorSource` retry/backoff + full table PK support, `bcmath` decimal reconciliation with opening-balance double-count detection, and `ArkanRepresentativeScopeService` customer isolation.
- Carry forward the signed v1.0.129 dependency runtime and synchronize Customer/Driver/Van identities to `1.0.132+132`.

## 1.0.131 - Arkan production convergence & fleet map recovery (#4447)

- Complete Arkan catalog sync (`wh_Items`, `wh_ItemBarCodes`, `wh_Stores`, `wh_Cars`, `wh_PriceTypes`, `wh_CustomerItemsPrice`), package-level pricing, and `wh_vw_ItemStock2Now` stock authority.
- Add live native-vs-Arkan customer ledger & credit limit reconciliation, `CreditLimit`/`PriceID` mapped updates, and portable GL/document reconciliation.
- Support Arkan `TransType = 50` sales orders, representative-to-driver phone verification & activation, historical dispatch blocking, and blocked outbound customer/order outbox protection.
- Add resumable bootstrap checkpoints, Super Admin operational control center, scoped `TrustServerCertificate` warning/opt-in, centralized map tile config with graceful degradation, and v1.0.131 upgrade continuity.

## 1.0.130 - Arkan integration release candidate (#4445)

- Add guarded Arkan ingestion, operational previews, reconciliation and local materialization.
- Map representatives to pending-contact driver identities, support scoped driver phone login, and record blocked outbound order intents.
- Preserve the v1.0.129 authenticated dependency runtime across upgrades; gate acceptance on real published v1.0.129 baselines and release validation.
- Production materialization and source writes remain gated pending verified operational acceptance.

## 1.0.129 - Bundled Composer runtime and Arkan Database Discovery

- Dashboard Update ZIPs now deliver a CI-built, audited, hash-locked Composer runtime (`backend/deps-1.0.129/`) that the installed 1.0.128 updater can transport without weakening `vendor/` protection.
- Runtime activation verifies every file hash against a signed pin, PHP platform and extensions, and a fresh-process Laravel/PDF/QR probe before an atomic pointer switch; any failure falls back to the previous runtime and the updater restores files and database.
- TCPDF 7 and tc-lib-barcode with generated PDF fonts for invoices, Arabic PDFs and QR codes.
- Includes Arkan Integration settings and schema-only Database Discovery; Arkan imports, synchronization and authority switches remain disabled by default.
- Release Factory proves the real published 1.0.128 to 1.0.129 Dashboard upgrade, data preservation and failed-activation recovery, and verifies signed provenance before publication.

## 1.0.128 - Native mixed-unit bag/carton checkout, catalog configuration and three-app compatibility (#4421)
- Add an isolated native cart line identity for each product and selling unit; preserve legacy rows and allow one carton plus loose bags in the same cart and order.
- Configure bag base price, number of bags per carton, and a controlled mixed/full-carton-only policy directly from Catalog → Products with authorized AR/EN management.
- Aggregate stock and commercial quota validation by base bag quantity across unit lines, while preserving line-level invoice/order and delivery snapshots.
- Update Customer cart UX and Driver delivery details; validate Van compatibility, three-app builds, and historical data preservation.
- Gate release on required exact-head CI, actual signed Setup ZIP fresh installation, direct 1.0.127→1.0.128 Update ZIP upgrade and synchronized 1.0.128+128 APKs. Do not equate CI build success with live deployment.

## 1.0.127 - Direct 1.0.125 Dashboard upgrade, customer-service assignment and migration recovery
- Fix the cramped Customer Service multi-assignee control on the Orders grid with an accessible RTL/LTR modal, prechecked current members, multi-selection and clear-all, preserving team scope, history and audit (PR #2496).
- Forward-port the data-preserving platform_owner_registry interrupted-migration recovery and the missing orders.customer_service_discount permission backfill before BuiltInJobRoleSeeder (from Recovery 125 r2 PR #2497).
- Build an immutable 1.0.127 Dashboard ZIP directly upgradeable from installed 1.0.125, including all 1.0.126 Dashboard/backend functionality; no intermediate 126 installation.
- Exercise the exact 125→127 Update ZIP on MySQL with a partial owner registry migration, missing discount permission, live order, assignment, discount audit, .env and uploads preserved.
- Ship one exact-commit full Laravel Setup ZIP with Composer production dependencies, signed OIDC build provenance, SHA-256 manifest and synchronized 1.0.127+127 Customer/Driver/Van APKs, with fresh install and upgrade acceptance.

## 1.0.126 - Customer signup entry restored under sign in (#2487)
- Register Customer Groups links in the Customers & Accounts admin sidebar for permitted B2B and B2C roles, with tenant-scoped navigation and AR/EN labels.

- Restore the visible, accessible **Sign up / إنشاء حساب** action immediately beneath the Customer App's primary sign-in button on the canonical business entry screen.
- Tap opens the existing bilingual self-service registration form (name, email, phone, password and confirmation); registration is handled by the existing authoritative `POST /api/v1/auth/register` endpoint with standard platform-account protections.
- Preserve login, remember-me, biometric sign-in, the unified customer account and existing wholesale/retail order routing. Add Arabic/English widget coverage for action placement, registration and return to login.
- Publish as the **next immutable patch release 1.0.126** after the already-published v1.0.125; never overwrite or falsely relabel signed v1.0.125 assets. Release Factory must generate the synchronized Setup/Update ZIPs, manifest and all three 1.0.126+126 APKs from the final protected-main commit.

## 1.0.125 - Customer groups, multi-agent customer service, discount safeguards and wholesale home updates

- Issue #2482 / PR #2483: introduce tenant/channel-scoped B2B and B2C customer-group management using canonical commercial groups and memberships, with many-to-many targeting, multi-group bulk add/remove, audit history and cross-tenant access denial.
- Allow multiple active Customer Service assignees per order with historical attribution, scope checks and a shared operations UI. Preserve the wholesale VAN ONLY and retail DRIVER ONLY fulfillment contracts.
- Apply controlled percentage concessions during the authorized Customer Service pending step, with required reason, idempotent revisions, bounded monetary calculations, rejection of issued invoices/paid orders/dispatch and customer notifications.
- Extend current wholesale Customer App home to consume published B2B storefront content; draft and public published revisions remain separate.
- Add an internally provisioned, singleton registered PLATFORM_OWNER authority, with audit, restricted role management and availability diagnostics; do not grant owner privileges to regular Super Admin.
- Production release target: Dashboard 1.0.124 → 1.0.125. Synchronized Customer, Driver and Van 1.0.125+125 binaries, Laravel Setup ZIP, Dashboard Update ZIP, version manifest, SHA-256 and release notes must be built by Release Factory from the final protected-main source commit. Passing PR CI alone is not publication or live-deployment evidence.

## 1.0.124 - Wholesale Flash Offers Customer App visibility and synchronized production release

- Merge owner-approved #2476 / PR #2477: enable independent Customer mobile App visibility for B2B Flash Offers in the wholesale Offers page without selecting individual audience members. Existing Van-only offers migrate safely to Customer App discovery without removing any configured targeting.
- Keep mandatory B2B Van-only ordering, delivery, pricing and inventory authority; do not enable B2B Customer Flash checkout or retail push/popups. Preserve B2C Driver-only routing and strict wholesale/retail data isolation.
- Include bilingual Dashboard controls, optional customer visibility switch, authenticated and guest B2B feed filtering, privacy/stock checks and regression tests covering empty audience, existing offers, and rejected direct Customer reservations.