# FOODEX v1.0.155 execution state

- Scope D implemented on top of published v1.0.154: driver delivery adjustment, invoice visibility, Play production track option, version bump to 1.0.155 (`VERSION` + customer/driver/van pubspecs `1.0.155+155`, synchronized for `scripts/validate-premerge-release-version.sh`; `docs/release/RELEASE_REGISTRY.json` intentionally not edited — release factory owns it).
- Root `UPDATE_NOTES_1.0.155.md` not created: root update-notes pattern ended at 1.0.142; canonical notes are `docs/release/UPDATE_NOTES_1.0.155.md`.

## Checklist / matrix

| Item | State | Evidence / notes |
| --- | --- | --- |
| Driver delivery adjustment API | Implemented | `POST /api/v1/driver/orders/{order}/delivery-adjustment` (driver runtime + fresh-location group). Assigned driver only, active assignment + in-progress order only, rejected after delivered/completed/cancelled/failed. Mandatory reason, delivered qty 0..ordered per item, final unit price for this order only, partial delivery supported (at least one item delivered). |
| Original preservation | Implemented | Migration `2026_12_28_230000_add_driver_delivery_adjustment_columns`: `order_items.delivered_quantity`/`final_unit_price`; original `quantity`/`unit_price` never overwritten, master product price untouched. Order keeps `pre_adjustment_grand_total`, reason/actor/at, `partial_delivery`, `expected_collection_amount`. |
| Totals / tax / collection recalc | Implemented | Subtotal from delivered lines; header discount/tax scaled by delivered-subtotal ratio; grand total via delta (delivery preserved). Issued invoice voided + reissued at adjusted lines (payments re-linked); expected collection from `DeliverySettlementService` settlement (`amount_to_collect_now`). |
| Audit | Implemented | Existing `AuditLogger`, event `delivery.order.adjusted` with before/after items + totals + reason. Invoice void/reissue audited by `InvoiceService`. |
| Driver app UI | Implemented (needs device/CI verification) | Completion sheet optional adjustment section (delivered qty + final price per item + mandatory reason + apply), wired from journey runtime only when repository supports it; `HttpDriverAssignmentRepository.submitDeliveryAdjustment`. No Flutter SDK in the authoring environment — analyze/test not run locally. |
| Invoice visibility | Implemented | Customer (`/invoices`, detail, `/download` PDF) and B2B finance (`/b2b/invoices`, detail, `/download` PDF) auto-visible; canonical `visibility_status`: `open` (issued, unpaid, not due), `unpaid` (past due), `partial`, `paid`, `pending_arkan_approval` (Arkan outbox blocked/pending for the order), `cancelled`. Paid/outstanding + `pdf_path` in payloads; status filter accepts canonical and raw values. |
| Play production option | Implemented (workflow only) | `.github/workflows/three-app-play-store.yml`: `delivery=production` → `upload-production` job, `tracks: production`, `environment: google-play-production`. Default stays `build_only`; `internal_testing`/`google-play-internal` unchanged. Docs: `docs/release/THREE_APP_STORE_SUBMISSION.md`. |
| Version bump | Implemented | `VERSION` 1.0.155; three pubspecs `1.0.155+155`; `CHANGELOG.md`, `docs/release/RELEASE_NOTES.md`, `docs/release/UPDATE_NOTES_1.0.155.md`. Registry untouched (factory). |
| Tests | Written, not run locally | `backend/tests/Feature/DriverDeliveryAdjustmentTest.php` (adjustment+partial+reissue+audit, non-assigned driver rejected, after-completion rejected, reason/qty validation, invoice visibility status + PDF). No `vendor/` in authoring environment; `php -l` clean on touched PHP. Run in CI. |

## External blockers (not code)

| Blocker | Owner / next step |
| --- | --- |
| Arkan writer approval | Arkan orders remain `pending_arkan_approval` (outbox `blocked`/`writer_not_approved`) until the approved Arkan posting contract/writer exists. No Arkan writes were enabled. |
| Production data verification | Verify on production/staging data: migration applied, a real partial-delivery adjustment reissues the invoice and updates expected collection, B2B ledger entries on a voided invoice revision (manual ledger adjustments stay on the old revision; payments re-link automatically), and invoice visibility for Arkan-pending orders. |
| Play service account | Create `google-play-production` Environment with required reviewers + `FOODEX_GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` secret; service account needs production-release permission for all three apps in Play Console. First AAB per app still manual. |
| Release factory | Registry entry, signed artifacts and publication for 1.0.155 are produced by the release factory, not this change. |

## Decisions

- Adjustment is an authorized, audited exception to the commercial-snapshot lock (`saveQuietly` on totals); originals survive on items + `pre_adjustment_grand_total` + audit before/after.
- Delivered quantity cannot exceed ordered quantity; all-zero delivery is rejected (use failed delivery).
- Unlisted items keep their prior adjustment, or count as fully delivered at original price on first adjustment.
- `pending_arkan_approval` takes precedence over paid/partial while the Arkan outbox is blocked.
