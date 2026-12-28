# FOODEX v1.0.153 execution state

- Implementation: #4511, draft PR #4510, `release/1.0.153-arkan-operational-convergence`.
- Baseline: published v1.0.152; main release sync `6e350fca510266a155a6e7888d621b2665d9118b`.
- Resumed implementation head: `7ddf600df909a577b0be3494a0aab70d3d09759d`; existing PR reopened. This checkpoint changes only `EXECUTION_STATE.md`.
- Last observed PR run `52242087723` was cancelled on the older PR head `43939ec5c997274572775741da324b4ffe88fda3`. No exact-head pass or artifact acceptance recorded.

| Phase | Evidence and remaining acceptance |
| --- | --- |
| 1 | Partial prior warehouse/routing work. `backend/app/Services/Arkan/ArkanManagedProductGuard.php` still gates specialized price/quantity locks on runtime authority. Review all mutation callers, preserve linked ownership during outages, validate canonical warehouse across all buying paths, then verify pricing, reservation and currency/document parity. |
| 2 | Open: pending B2B linkage, duplicate-phone handling, Customer/Driver authentication and opt-in OTP. |
| 3 | Partial prior routing work; no regression certification. Verify Driver-first/Van fallback, active assignment exclusion, credit commitments, idempotency and delivery/custody adjustments. |
| 4 | Open: local versus official accounting, invoice convergence and durable outboxes. Do not enable Arkan writes without approved posting contract. |
| 5 | Open: Customer/Driver integration and Van/B2C regressions without redesign. |
| 6 | Open: diagnostics, cPanel backup/retention and recovery, exact-head CI and final signed Setup/Update/mobile artifacts, fresh install and v1.0.152 upgrade. |

## Owner decisions and evidence boundaries

Arkan owns linked B2B master data, prices, physical warehouse stock and official accounting, even when source reads are stale or disabled. FOODEX owns merchandising, reservations, operations and settlements. B2B routing is Driver first, eligible Van fallback, otherwise awaiting dispatch; preserve existing assignments and never dispatch imported history. B2C behavior is unchanged. Keep FOODEX promotions installed but block application in integrated B2B. Source key 17 is a warehouse candidate, not an approved production default. Keep delivered commitments until matching posting and reflected stock are both evidenced; 75% allocation and five-minute checkout freshness are configurable defaults. Keep EGP/USD separate and quarantine ambiguous documents; no historical financial mutation based on counts alone.

Production evidence still required: original currency/rate/allocation documents for six accounting discrepancies, current grouped customer conflicts, approved warehouse mapping and package/tier/contract parity. No production writes or deployment were performed from this checkpoint.

## Next executable action

Use an authenticated repository checkout with PHP, Composer and repository dependencies. Run `bash ./scripts/worker-start.sh` on the canonical branch and inspect reopened exact-head checks. Add a regression for linked price/quantity edits with authority off, then update the existing write guard and its relevant callers without affecting native B2C records. Run `bash ./scripts/worker-preflight.sh --ci-parity` before pushing executable changes. Current shell Git access returned 403 and PHP/Composer were unavailable, so no application changes or tests were run in this checkpoint. Do not promote v1.0.153 without full acceptance.
