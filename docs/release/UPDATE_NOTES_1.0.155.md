# FOODEX 1.0.155

Driver delivery adjustment: the assigned driver can record delivered quantities (partial delivery) and the final unit price for that order only, with a mandatory reason, before completing delivery. Original ordered quantity/price are preserved, the master product price is never changed, order totals/tax and the expected collection are recalculated, and the issued invoice is voided + reissued at the adjusted lines. Adjustments are audit-logged and rejected after order completion.

Invoice visibility: customer and B2B invoice list/detail are auto-visible with canonical `visibility_status` (`open` / `unpaid` / `partial` / `paid` / `pending_arkan_approval` / `cancelled`), paid/outstanding amounts and a PDF path; PDF download endpoints are unchanged.

Google Play: the three-app workflow gains `delivery=production` (`tracks: production`) behind the `google-play-production` Environment approval. Default remains `build_only`; `internal_testing` is unchanged.

Migration: `2026_12_28_230000_add_driver_delivery_adjustment_columns` adds `order_items.delivered_quantity`, `order_items.final_unit_price` and order-level adjustment/expected-collection columns. Run migrations before/with the code update.
