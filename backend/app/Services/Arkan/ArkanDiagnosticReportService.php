<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generates sanitized downloadable JSON & CSV Diagnostic and Reconciliation Reports.
 * Strictly strips passwords, connection strings, hosts, tokens, and unnecessary PII.
 */
final class ArkanDiagnosticReportService
{
    public function __construct(
        private readonly ArkanReadinessService $readiness,
        private readonly ArkanGateService $gate,
        private readonly ArkanReconciliationService $reconciler,
        private readonly ArkanImportWizardService $wizard,
    ) {}

    /** @return array<string,mixed> */
    public function build(string $environment = 'production'): array
    {
        $readinessEval = $this->readiness->evaluate($environment, runLiveProbe: false);
        $gateDiag = $this->gate->diagnostics($readinessEval);
        $reconcile = $this->reconciler->cachedReport($environment) ?? $this->reconciler->buildReport($environment);
        $latestParityRun = Schema::hasTable('arkan_reconciliation_runs')
            ? DB::table('arkan_reconciliation_runs')
                ->where('environment', $environment)
                ->where('status', 'completed')
                ->orderByDesc('created_at')
                ->first()
            : null;
        $activeDiscrepancies = Schema::hasTable('arkan_reconciliation_discrepancies')
            ? DB::table('arkan_reconciliation_discrepancies')
                ->where('environment', $environment)
                ->whereIn('lifecycle_status', ['new', 'persistent', 'reopened'])
                ->count()
            : 0;
        $previewCounts = $this->wizard->computePreviewCounts($environment);

        $tablesAndColumns = [];
        $primaryKeys = [];
        foreach (ArkanSourceCatalog::tables() as $table) {
            $cols = ArkanSourceCatalog::allowedColumns($table);
            $tablesAndColumns[$table] = [
                'columns' => $cols,
                'column_count' => count($cols),
                'primary_key' => ArkanSourceCatalog::primaryKey($table),
            ];
            $primaryKeys[$table] = ArkanSourceCatalog::primaryKey($table);
        }

        $relationships = [
            ['from' => 'wh_Items.ItemGroupId', 'to' => 'wh_ItemGroups.ID'],
            ['from' => 'wh_Items.ItemSubGroupId', 'to' => 'wh_ItemSubGroups.ID'],
            ['from' => 'wh_ItemSubGroups.ParentID', 'to' => 'wh_ItemGroups.ID'],
            ['from' => 'wh_ItemBarCodes.ItemId', 'to' => 'wh_Items.ID'],
            ['from' => 'wh_CustomerItemsPrice.CustomerID', 'to' => 'wh_Customers.ID'],
            ['from' => 'wh_CustomerItemsPrice.ItemID', 'to' => 'wh_Items.ID'],
            ['from' => 'wh_Customers.PriceID', 'to' => 'wh_PriceTypes.ID'],
            ['from' => 'wh_Customers.SalesRepId', 'to' => 'wh_SalesReps.ID'],
            ['from' => 'wh_TransHeader.CustomerId', 'to' => 'wh_Customers.ID'],
            ['from' => 'wh_TransDetails.HeaderId', 'to' => 'wh_TransHeader.HeaderId'],
            ['from' => 'wh_TransDetails.ItemID', 'to' => 'wh_Items.ID'],
            ['from' => 'wh_PrTrans.CustomerId', 'to' => 'wh_Customers.ID'],
            ['from' => 'wh_PrTrans.InvHeaderID', 'to' => 'wh_TransHeader.HeaderId'],
            ['from' => 'wh_vw_ItemStock2Now.ItemID', 'to' => 'wh_Items.ID'],
        ];

        $entityMappings = [];
        foreach (ArkanImportWizardService::ENTITY_CONFIG as $entity => $cfg) {
            $entityMappings[$entity] = [
                'source_table' => $cfg['table'],
                'target_table' => $cfg['target'],
                'available' => (int) ($previewCounts[$entity]['available'] ?? 0),
                'mapped_existing' => (int) ($previewCounts[$entity]['existing'] ?? 0),
                'new_pending' => (int) ($previewCounts[$entity]['new'] ?? 0),
                'conflicts' => (int) ($previewCounts[$entity]['conflicts'] ?? 0),
            ];
        }

        $duplicateRisks = Schema::hasTable('arkan_import_conflicts')
            ? DB::table('arkan_import_conflicts')
                ->where('scope_key', 'global')
                ->select('source_table', 'reason')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('source_table', 'reason')
                ->get()
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        $syncErrors = Schema::hasTable('arkan_sync_runs')
            ? DB::table('arkan_sync_runs')
                ->where('environment', $environment)
                ->where('status', 'failed')
                ->orderByDesc('created_at')
                ->limit(25)
                ->get(['id', 'domain', 'mode', 'error_code', 'created_at'])
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        $recommendations = array_values(array_unique(array_filter(array_map(
            static fn (array $b): string => (string) ($b['action'] ?? ''),
            $gateDiag['blockers'] ?? [],
        ))));

        return [
            'format' => 'foodex-arkan-diagnostic-report-v2',
            'generated_at_utc' => now('UTC')->toIso8601String(),
            'reconciliation_run_id' => $latestParityRun !== null ? (string) $latestParityRun->id : null,
            'snapshot_at' => $latestParityRun !== null ? ($latestParityRun->snapshot_at ?? null) : null,
            'active_discrepancies_count' => $activeDiscrepancies,
            'environment' => $environment,
            'sanitized_no_secrets_or_pii' => true,
            'source_schema' => [
                'database' => 'Foodex',
                'stock_view' => ArkanReadinessService::REQUIRED_STOCK_VIEW,
                'stock_view_columns' => ArkanReadinessService::STOCK_VIEW_COLUMNS,
            ],
            'tables_and_columns' => $tablesAndColumns,
            'primary_keys' => $primaryKeys,
            'relationships' => $relationships,
            'entity_mappings' => $entityMappings,
            'record_counts' => [
                'staged_by_table' => $reconcile['staged'] ?? [],
                'source_preview' => $reconcile['counts'] ?? [],
            ],
            'missing_records' => array_map(
                static fn (array $m): int => (int) $m['new_pending'],
                $entityMappings,
            ),
            'duplicate_and_conflict_records' => $duplicateRisks,
            'financial_differences' => [
                'summary' => $reconcile['nativeComparison']['summary'] ?? [],
                'customers' => array_map(
                    static fn (array $row): array => [
                        'source_customer_id' => $row['source_customer_id'],
                        'b2b_customer_id' => $row['b2b_customer_id'],
                        'source_credit_limit' => $row['source_credit_limit'],
                        'native_credit_limit' => $row['native_credit_limit'],
                        'credit_limit_diff' => $row['credit_limit_diff'],
                        'source_balance' => $row['source_balance'],
                        'native_balance' => $row['native_balance'],
                        'balance_diff' => $row['balance_diff'],
                        'reasons' => $row['reasons'] ?? [],
                        'status' => $row['status'],
                    ],
                    $reconcile['nativeComparison']['rows'] ?? [],
                ),
            ],
            'stock_differences' => $reconcile['stockComparison'] ?? [],
            'pricing_differences' => $reconcile['priceComparison'] ?? [],
            'sync_errors' => $syncErrors,
            'runtime_capabilities' => [
                'readiness_score' => ($readinessEval['score'] ?? 0).'/'.($readinessEval['total_checks'] ?? 0),
                'mode' => $readinessEval['mode'] ?? null,
                'connection_ok' => $readinessEval['connection_ok'] ?? false,
                'latency_ms' => $readinessEval['latency_ms'] ?? null,
                'last_successful_connection_at' => $readinessEval['last_successful_connection_at'] ?? null,
                'checks' => $readinessEval['checks'] ?? [],
                'gates' => $gateDiag['gates'] ?? [],
            ],
            'recommendations' => $recommendations,
        ];
    }

    public function toCsv(string $environment = 'production'): string
    {
        $report = $this->build($environment);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        try {
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Section', 'Entity / Key', 'Source Value', 'Native Value', 'Difference', 'Status / Details']);
            fputcsv($handle, [
                'Run Metadata',
                'run_id='.(string) ($report['reconciliation_run_id'] ?? 'none'),
                'snapshot_at='.(string) ($report['snapshot_at'] ?? ''),
                'active_discrepancies='.(int) ($report['active_discrepancies_count'] ?? 0),
                '',
                'environment='.$environment,
            ]);

            foreach (($report['entity_mappings'] ?? []) as $entity => $m) {
                fputcsv($handle, [
                    'Entity Mapping',
                    (string) $entity.' ('.($m['source_table'] ?? '').' -> '.($m['target_table'] ?? '').')',
                    (string) ($m['available'] ?? 0),
                    (string) ($m['mapped_existing'] ?? 0),
                    (string) ($m['new_pending'] ?? 0),
                    'conflicts='.(int) ($m['conflicts'] ?? 0),
                ]);
            }

            foreach (($report['financial_differences']['customers'] ?? []) as $c) {
                fputcsv($handle, [
                    'Financial Reconciliation',
                    'Customer #'.($c['source_customer_id'] ?? '').' (B2B #'.($c['b2b_customer_id'] ?? '').')',
                    (string) ($c['source_balance'] ?? ''),
                    (string) ($c['native_balance'] ?? ''),
                    (string) ($c['balance_diff'] ?? ''),
                    ($c['status'] ?? '').' '.implode(';', (array) ($c['reasons'] ?? [])),
                ]);
            }

            foreach (($report['stock_differences']['rows'] ?? []) as $s) {
                fputcsv($handle, [
                    'Stock Reconciliation',
                    'Item #'.($s['source_item_id'] ?? '').' @ Loc #'.($s['source_location_id'] ?? ''),
                    (string) ($s['source_qty'] ?? ''),
                    (string) ($s['native_qty'] ?? ''),
                    (string) ($s['diff'] ?? ''),
                    (string) ($s['status'] ?? ''),
                ]);
            }

            foreach (($report['pricing_differences']['rows'] ?? []) as $p) {
                fputcsv($handle, [
                    'Price Reconciliation',
                    (string) ($p['sku'] ?? 'Item #'.$p['source_item_id']),
                    (string) ($p['source_price'] ?? ''),
                    (string) ($p['native_price'] ?? ''),
                    (string) ($p['diff'] ?? ''),
                    (string) ($p['status'] ?? ''),
                ]);
            }

            rewind($handle);

            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }
}
