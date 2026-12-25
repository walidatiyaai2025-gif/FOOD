# FOODEX 1.0.138 Update Notes

- **Target version:** `1.0.138` (minimum current version: `1.0.137`)
- **Report Registry & Parity Engine:** Adds `ArkanReportRegistry`, `ArkanParityEngineService`, persistent `arkan_reconciliation_runs` / `arkan_reconciliation_discrepancies` tables, `FOODEX-Arkan-Reconciliation.json` export, and approved corrective resync.
- **Packages, Pricing & Ledger Performance:** Preserves `source_cost` per package (`Pkg1..Pkg5`), blocks unintended zero-price sales in `ArkanPriceAuthority`, and adds `source_customer_id`/`source_header_id` indexes on `arkan_preview_rows` for SQL-side pagination in `ArkanPreviewController::customerLedger`.
