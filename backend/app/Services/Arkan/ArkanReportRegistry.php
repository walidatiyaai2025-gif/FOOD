<?php

namespace App\Services\Arkan;

/**
 * Versioned registry of all discovered Arkan ERP reports, their authoritative
 * source tables/views, calculation formulas, FOODEX implementation locations,
 * and verification statuses. Unknown semantics are marked `blocked`, never `verified`.
 */
final class ArkanReportRegistry
{
    public const REGISTRY_VERSION = '1.0.138';

    /**
     * @return list<array<string,mixed>>
     */
    public static function all(): array
    {
        return [
            [
                'id' => 'RPT-001',
                'name' => 'Product Master Data',
                'domain' => 'products',
                'source_tables' => ['wh_Items', 'wh_ItemGroups', 'wh_ItemSubGroups'],
                'formula' => '1 row per wh_Items.ID mapped to products via arkan_import_links',
                'joins' => 'wh_Items.ItemGroupId -> wh_ItemGroups.ID; ItemSubGroupId -> wh_ItemSubGroups.ID',
                'date_semantics' => 'snapshot',
                'posting_status' => 'active_and_inactive',
                'scope' => 'store_catalog',
                'currency_precision' => 'N/A',
                'foodex_location' => 'ArkanAdditiveMaterializer::apply(products)',
                'acceptance_test' => 'ArabicIntegrityAndReconciliationV136Test',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-002',
                'name' => 'Product Packages, Conversions & Barcodes (Pkg1..Pkg5)',
                'domain' => 'packages',
                'source_tables' => ['wh_Items', 'wh_ItemBarCodes'],
                'formula' => 'Canonical identity ItemID + PackageNumber (1..5); barcodes are non-unique aliases; preserve original Pkg{N}Cost without recalculation',
                'joins' => 'wh_ItemBarCodes.ItemID -> wh_Items.ID',
                'date_semantics' => 'snapshot',
                'posting_status' => 'all',
                'scope' => 'product_selling_units',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanAdditiveMaterializer::ensureSellingUnits',
                'acceptance_test' => 'ArkanFullParityV138Test::test_product_336_and_package_cost_preservation',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-003',
                'name' => 'Price Lists & Customer-Specific Pricing',
                'domain' => 'pricing',
                'source_tables' => ['wh_Items', 'wh_PriceTypes', 'wh_CustomerItemsPrice'],
                'formula' => 'Customer contract price -> mapped tier price (1..5) for exact package_number; zero/missing prices blocked from unintended fallback',
                'joins' => 'wh_CustomerItemsPrice.(CustomerId, ItemId, PackageNo)',
                'date_semantics' => 'latest_observation',
                'posting_status' => 'active',
                'scope' => 'b2b_store_tier',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanPriceAuthority::resolvePackagePrice',
                'acceptance_test' => 'ArkanFullParityV138Test::test_pricing_authority_blocks_unintended_zero_and_missing_tiers',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-004',
                'name' => 'Live Warehouse & Van Inventory Balances',
                'domain' => 'stock',
                'source_tables' => ['wh_vw_ItemStock2Now', 'wh_Stores', 'wh_Cars'],
                'formula' => 'Authoritative live stock in base units from wh_vw_ItemStock2Now; carton/remainder = divmod(base, conversion_factor)',
                'joins' => 'ItemID -> wh_Items.ID; StoreId -> wh_Stores.ID / wh_Cars.ID (IsCarTrans)',
                'date_semantics' => 'live_view',
                'posting_status' => 'current',
                'scope' => 'warehouse_and_van',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanCurrentStockSync',
                'acceptance_test' => 'ArkanFullParityV138Test::test_stock_carton_remainder_fixtures',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-005',
                'name' => 'Historical Inventory On-Hand Cutoff',
                'domain' => 'stock',
                'source_tables' => ['wh_ItemStockOnHand'],
                'formula' => 'Historical stock snapshot at StockDate cutoff (separate from live wh_vw_ItemStock2Now)',
                'joins' => 'ItemID -> wh_Items.ID; StoreID -> wh_Stores.ID',
                'date_semantics' => 'cutoff_date',
                'posting_status' => 'snapshot',
                'scope' => 'warehouse',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanStockPreview',
                'acceptance_test' => 'ArkanFullParityV138Test::test_stock_carton_remainder_fixtures',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-006',
                'name' => 'Sales Invoices & Invoice Line Details',
                'domain' => 'invoices',
                'source_tables' => ['wh_TransHeader', 'wh_TransDetails', 'wh_TransTypes'],
                'formula' => 'NetTotal = Total - Discount + Tax; Type 50 = Sales Order',
                'joins' => 'wh_TransDetails.HeaderId -> wh_TransHeader.HeaderId',
                'date_semantics' => 'TransDate',
                'posting_status' => 'GlPosted / Status',
                'scope' => 'branch_customer',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanOperationalSync & ArkanReconciliationService',
                'acceptance_test' => 'ArkanFullParityV138Test::test_customer_46_statement_and_no_double_deduction',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-007',
                'name' => 'Customer Account Statement & Running Balances',
                'domain' => 'accounting',
                'source_tables' => ['wh_Customers', 'wh_TransHeader', 'wh_PrTrans', 'gl_EntryHeader', 'gl_EntryDetails'],
                'formula' => 'Closing = Opening + PeriodDebits(Sales) - PeriodCredits(Receipts/Returns); never subtract invoice Paid and linked receipt twice',
                'joins' => 'CustomerId -> wh_Customers.ID',
                'date_semantics' => 'period_from_to',
                'posting_status' => 'posted',
                'scope' => 'b2b_customer',
                'currency_precision' => 'EGP decimal(14,3)',
                'foodex_location' => 'B2bAccountLedgerService & ArkanReconciliationService',
                'acceptance_test' => 'ArkanFullParityV138Test::test_customer_46_statement_and_no_double_deduction',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-008',
                'name' => 'Collections & Payment Receipts',
                'domain' => 'payments',
                'source_tables' => ['wh_PrTrans', 'wh_PrTransDtls', 'wh_PrTransTypes'],
                'formula' => 'Allocated receipts reduce receivable without double-counting invoice.Paid',
                'joins' => 'wh_PrTransDtls.HeaderId -> wh_PrTrans.ID',
                'date_semantics' => 'TransDate',
                'posting_status' => 'posted',
                'scope' => 'b2b_customer',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanReconciliationService',
                'acceptance_test' => 'ArkanFullParityV138Test::test_customer_46_statement_and_no_double_deduction',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-009',
                'name' => 'Sales Representatives & Customer Assignments',
                'domain' => 'representatives',
                'source_tables' => ['wh_SalesReps', 'wh_Customers'],
                'formula' => 'Rep scope isolation; B2B = VAN ONLY, B2C = DRIVER ONLY',
                'joins' => 'wh_Customers.RepId -> wh_SalesReps.ID',
                'date_semantics' => 'snapshot',
                'posting_status' => 'active',
                'scope' => 'representative',
                'currency_precision' => 'N/A',
                'foodex_location' => 'ArkanRepresentativeScopeService',
                'acceptance_test' => 'ArkanSyncSchedulingTest',
                'status' => 'verified',
            ],
            [
                'id' => 'RPT-010',
                'name' => 'General Ledger Journals & Trial Balance',
                'domain' => 'gl',
                'source_tables' => ['gl_EntryHeader', 'gl_EntryDetails', 'gl_TempEntryHeader', 'gl_TempEntryDetails'],
                'formula' => 'Debit = Credit per posted journal batch',
                'joins' => 'gl_EntryDetails.HeaderID -> gl_EntryHeader.HeaderID',
                'date_semantics' => 'posting_period',
                'posting_status' => 'posted_vs_temp',
                'scope' => 'company_branch',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'ArkanReconciliationService',
                'acceptance_test' => null,
                'status' => 'blocked',
                'blocked_reason' => 'Requires live Arkan chart-of-accounts mapping export from production.',
            ],
            [
                'id' => 'RPT-011',
                'name' => 'Supplier Statements, Purchase Invoices & Purchase Returns',
                'domain' => 'purchases',
                'source_tables' => ['wh_TransHeader', 'wh_TransDetails'],
                'formula' => 'Awaiting authoritative Arkan supplier/purchase TransType definitions',
                'joins' => 'wh_TransDetails.HeaderId -> wh_TransHeader.HeaderId',
                'date_semantics' => 'TransDate',
                'posting_status' => 'posted',
                'scope' => 'supplier_branch',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'Pending supplier module',
                'acceptance_test' => null,
                'status' => 'blocked',
                'blocked_reason' => 'Supplier module & purchase TransType semantics not yet imported from production Arkan.',
            ],
            [
                'id' => 'RPT-012',
                'name' => 'Inventory Valuation & Cost of Goods Sold',
                'domain' => 'valuation',
                'source_tables' => ['wh_Items', 'wh_ItemStockOnHand', 'wh_TransDetails'],
                'formula' => 'Weighted average vs FIFO valuation pending accountant-approved Arkan report export',
                'joins' => 'ItemID -> wh_Items.ID',
                'date_semantics' => 'cutoff_date',
                'posting_status' => 'posted',
                'scope' => 'warehouse',
                'currency_precision' => 'decimal(14,3)',
                'foodex_location' => 'Pending valuation export verification',
                'acceptance_test' => null,
                'status' => 'blocked',
                'blocked_reason' => 'Requires accountant-approved Arkan inventory valuation export to certify costing method.',
            ],
        ];
    }

    /** @return array{total:int,verified:int,blocked:int,coverage_pct:float} */
    public static function coverage(): array
    {
        $all = self::all();
        $total = count($all);
        $verified = count(array_filter($all, static fn (array $r): bool => $r['status'] === 'verified'));
        $blocked = count(array_filter($all, static fn (array $r): bool => $r['status'] === 'blocked'));

        return [
            'total' => $total,
            'verified' => $verified,
            'blocked' => $blocked,
            'coverage_pct' => $total > 0 ? round(($verified / $total) * 100, 2) : 0.0,
        ];
    }
}
