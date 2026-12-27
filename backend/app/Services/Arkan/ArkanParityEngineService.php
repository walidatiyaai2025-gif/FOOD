<?php

namespace App\Services\Arkan;

use App\Services\DashboardCacheService;
use App\Services\PerformanceProfilerService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Permanent Production Data Reconciliation Engine, Persistent Discrepancy Lifecycle,
 * Machine-Readable Diagnostic JSON Exporter (`FOODEX-Arkan-Reconciliation.json`),
 * and Approved Corrective Resync Coordinator.
 */
final class ArkanParityEngineService
{
    public const SCHEMA_VERSION = '1.0.140';

    public const MAPPING_VERSION = '1.0.140';

    public const RULES_VERSION = '1.0.140';

    public const RESYNC_QUEUE_KEY = 'arkan:orchestrator:queued_resyncs';

    public function __construct(
        private readonly ArkanReconciliationService $reconciler,
        private readonly ArkanArabicRepairService $arabicRepair,
        private readonly ArkanIntegrationSettings $settings,
        private readonly PerformanceProfilerService $profiler,
        private readonly DashboardCacheService $dashboardCache,
    ) {}

    /**
     * Execute a full or domain-scoped reconciliation run and persist discrepancy lifecycle.
     *
     * @return array<string,mixed>
     */
    public function runReconciliation(string $environment = 'production', string $scope = 'full'): array
    {
        $runId = (string) Str::uuid();
        $appVersion = trim((string) @file_get_contents(base_path('../VERSION'))) ?: self::SCHEMA_VERSION;
        $now = now('UTC');

        $this->reconciler->invalidateCache($environment);
        $report = $this->reconciler->buildReport($environment);
        $arabicScan = $this->arabicRepair->scan($environment);
        $coverage = ArkanReportRegistry::coverage();

        $detected = $this->collectDiscrepancies($environment, $scope, $report, $arabicScan);

        $matched = (int) ($report['nativeComparison']['summary']['matched_customers'] ?? 0)
            + (int) ($report['stockComparison']['summary']['matched'] ?? 0)
            + (int) ($report['priceComparison']['summary']['matched'] ?? 0);
        $mismatched = count(array_filter($detected, static fn (array $d): bool => $d['severity'] !== 'blocked'));
        $totalChecked = $matched + $mismatched;
        $matchRate = $totalChecked > 0 ? round(($matched / $totalChecked) * 100, 2) : 100.0;

        $this->persistDiscrepancyLifecycle($runId, $environment, $detected, $now);

        $missingCount = count(array_filter($detected, static fn (array $d): bool => in_array((string) ($d['actual_value'] ?? ''), ['missing_native_ledger', 'missing_native_price', 'unmapped_native_inventory'], true)));

        if (Schema::hasTable('arkan_reconciliation_runs')) {
            $activeByDomain = [];
            foreach ($detected as $d) {
                $dom = (string) ($d['domain'] ?? 'unknown');
                $activeByDomain[$dom] = ($activeByDomain[$dom] ?? 0) + 1;
            }
            $expectedAndActualTotals = [
                'customers' => $report['nativeComparison']['summary'] ?? [],
                'stock' => $report['stockComparison']['summary'] ?? [],
                'prices' => $report['priceComparison']['summary'] ?? [],
            ];

            DB::table('arkan_reconciliation_runs')->insert([
                'id' => $runId,
                'environment' => $environment,
                'app_version' => $appVersion,
                'mapping_version' => self::MAPPING_VERSION,
                'status' => 'completed',
                'scope' => $scope,
                'matched_count' => $matched,
                'mismatched_count' => $mismatched,
                'missing_count' => $missingCount,
                'extra_count' => 0,
                'duplicate_count' => 0,
                'blocked_reports_count' => $coverage['blocked'],
                'report_coverage_pct' => $coverage['coverage_pct'],
                'match_rate_pct' => $matchRate,
                'summary' => json_encode([
                    'coverage' => $coverage,
                    'arabic_corrupted' => (int) ($arabicScan['total_corrupted'] ?? 0),
                    'active_discrepancies_count' => $mismatched,
                    'active_by_domain' => $activeByDomain,
                    'expected_and_actual_totals' => $expectedAndActualTotals,
                ], JSON_THROW_ON_ERROR),
                'snapshot_at' => $now,
                'completed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $this->exportDiagnosticJson($environment, $runId);
    }

    /**
     * Generate complete, secret-free machine-readable `FOODEX-Arkan-Reconciliation.json`.
     *
     * @return array<string,mixed>
     */
    public function exportDiagnosticJson(string $environment = 'production', ?string $runId = null): array
    {
        $appVersion = trim((string) @file_get_contents(base_path('../VERSION'))) ?: self::SCHEMA_VERSION;
        $latestRun = Schema::hasTable('arkan_reconciliation_runs')
            ? DB::table('arkan_reconciliation_runs')
                ->where('environment', $environment)
                ->when($runId !== null, static fn ($q) => $q->where('id', $runId))
                ->orderByDesc('created_at')
                ->first()
            : null;

        $effectiveRunId = $latestRun !== null ? (string) $latestRun->id : ($runId ?? (string) Str::uuid());
        $conn = $this->settings->connection($environment);
        $sourceFingerprint = hash('sha256', implode('|', [
            (string) ($conn['mode'] ?? 'direct_sql'),
            (string) ($conn['host'] ?? ''),
            (string) ($conn['database'] ?? ''),
        ]));

        $discrepancies = Schema::hasTable('arkan_reconciliation_discrepancies')
            ? DB::table('arkan_reconciliation_discrepancies')
                ->where('environment', $environment)
                ->orderBy('id')
                ->get()
                ->map(static fn (object $row): array => [
                    'fingerprint' => (string) $row->fingerprint,
                    'severity' => (string) $row->severity,
                    'domain' => (string) $row->domain,
                    'report_name' => (string) $row->report_name,
                    'source_key' => $row->source_key,
                    'target_id' => $row->target_id,
                    'field_name' => (string) $row->field_name,
                    'expected_value' => $row->expected_value,
                    'actual_value' => $row->actual_value,
                    'difference' => $row->difference,
                    'source_table' => $row->source_table,
                    'target_table' => $row->target_table,
                    'evidence_provenance' => 'arkan_preview_rows+native_tables',
                    'suspected_mapping_rule' => (string) $row->domain.'.canonical_parity',
                    'suspected_code_path' => $row->suspected_code_path,
                    'observed_vs_inferred' => 'observed',
                    'requires_code_fix' => (bool) $row->requires_code_fix,
                    'requires_resync' => (bool) $row->requires_resync,
                    'first_seen' => $row->first_seen_at,
                    'last_seen' => $row->last_seen_at,
                    'status' => (string) $row->lifecycle_status,
                ])
                ->all()
            : [];

        $registry = ArkanReportRegistry::all();
        $coverage = ArkanReportRegistry::coverage();
        $blockedReports = array_values(array_filter($registry, static fn (array $r): bool => $r['status'] === 'blocked'));
        $runSummary = $latestRun !== null ? json_decode((string) ($latestRun->summary ?? '{}'), true) : [];
        $runSummary = is_array($runSummary) ? $runSummary : [];
        $totalsFromRun = $runSummary['expected_and_actual_totals'] ?? null;
        if (! is_array($totalsFromRun)) {
            $cachedReport = $this->reconciler->cachedReport($environment) ?? $this->reconciler->buildReport($environment);
            $totalsFromRun = [
                'customers' => $cachedReport['nativeComparison']['summary'] ?? [],
                'stock' => $cachedReport['stockComparison']['summary'] ?? [],
                'prices' => $cachedReport['priceComparison']['summary'] ?? [],
            ];
        }
        $activeDiscrepanciesCount = count(array_filter(
            $discrepancies,
            static fn (array $d): bool => in_array($d['status'], ['new', 'persistent', 'reopened'], true),
        ));

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'run_id' => $effectiveRunId,
            'generated_at' => now('UTC')->toIso8601String(),
            'app_version' => $appVersion,
            'git_sha' => $this->resolveGitSha(),
            'mapping_version' => self::MAPPING_VERSION,
            'rules_version' => self::RULES_VERSION,
            'source_fingerprint' => $sourceFingerprint,
            'snapshot_ids' => ['environment' => $environment, 'run_id' => $effectiveRunId],
            'cutoff_timestamps' => [
                'snapshot_at' => $latestRun !== null ? ($latestRun->snapshot_at ?? now('UTC')->toIso8601String()) : now('UTC')->toIso8601String(),
                'completed_at' => $latestRun !== null ? ($latestRun->completed_at ?? null) : null,
            ],
            'timezone' => 'Asia/Kuwait',
            'currency' => 'EGP',
            'comparison_scope' => $latestRun !== null ? ($latestRun->scope ?? 'full') : 'full',
            'report_filters' => ['environment' => $environment],
            'synchronization_checkpoints' => Schema::hasTable('arkan_sync_runs')
                ? DB::table('arkan_sync_runs')->where('environment', $environment)->orderByDesc('updated_at')->limit(5)->get(['id', 'domain', 'status', 'updated_at'])->all()
                : [],
            'coverage_statistics' => $coverage,
            'report_registry_results' => $registry,
            'expected_and_actual_totals' => $totalsFromRun,
            'active_discrepancies_count' => $activeDiscrepanciesCount,
            'discrepancies' => $discrepancies,
            'performance_diagnostics' => $this->profiler->summary()['runtime'] ?? [],
            'encoding_diagnostics' => $this->arabicRepair->cachedScan($environment) ?? ['total_corrupted' => 0, 'domains' => []],
            'blocked_report_definitions' => $blockedReports,
            'suspected_programming_defects' => array_values(array_unique(array_filter(array_column($discrepancies, 'suspected_code_path')))),
            'recommended_corrective_actions' => [
                $discrepancies === [] ? 'No active discrepancies detected in linked scope.' : 'Generate corrective resync plan, create backup, and execute Super Admin approved resync.',
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function historyComparison(string $environment = 'production'): array
    {
        if (! Schema::hasTable('arkan_reconciliation_runs')) {
            return ['runs' => [], 'previous' => null, 'current' => null];
        }

        $runs = DB::table('arkan_reconciliation_runs')
            ->where('environment', $environment)
            ->orderByDesc('created_at')
            ->limit(15)
            ->get()
            ->all();

        $current = $runs[0] ?? null;
        $previous = $runs[1] ?? null;

        return [
            'runs' => $runs,
            'previous' => $previous,
            'current' => $current,
            'discrepancy_delta' => ($current !== null && $previous !== null)
                ? ((int) $current->mismatched_count - (int) $previous->mismatched_count)
                : 0,
        ];
    }

    /** @return array<string,mixed> */
    public function generateResyncPlan(string $environment = 'production'): array
    {
        $open = Schema::hasTable('arkan_reconciliation_discrepancies')
            ? DB::table('arkan_reconciliation_discrepancies')
                ->where('environment', $environment)
                ->whereIn('lifecycle_status', ['new', 'persistent', 'reopened'])
                ->get()
            : collect();

        $byDomain = [];
        foreach ($open as $d) {
            $byDomain[$d->domain] = ($byDomain[$d->domain] ?? 0) + 1;
        }

        $plan = [
            'plan_id' => 'resync-plan-'.now('UTC')->format('YmdHis').'-'.Str::lower(Str::random(6)),
            'environment' => $environment,
            'created_at' => now('UTC')->toIso8601String(),
            'total_affected' => $open->count(),
            'domains' => $byDomain,
            'preserves_native_orders' => true,
            'preserves_external_writes' => 'blocked',
        ];

        Cache::put("arkan.resync_plan.{$environment}", $plan, now()->addHours(2));

        return $plan;
    }

    /** @return array<string,mixed> */
    public function executeApprovedResync(
        string $environment,
        int $actorId,
        bool $skipLease = false,
        string $scope = 'full',
    ): array {
        $lock = $skipLease ? null : Cache::lock(ArkanRuntimeOrchestrator::HEAVY_LEASE_KEY, 600);
        if ($lock !== null && ! $lock->get()) {
            throw new RuntimeException('Another resource-intensive Arkan operation holds the active lease.');
        }

        try {
            $beforeOpen = Schema::hasTable('arkan_reconciliation_discrepancies')
                ? DB::table('arkan_reconciliation_discrepancies')
                    ->where('environment', $environment)
                    ->whereIn('lifecycle_status', ['new', 'persistent', 'reopened'])
                    ->count()
                : 0;

            $backupId = $this->arabicRepair->createBackupSnapshot($environment, $actorId);

            $ledgerResult = ['operational_applied' => 0, 'ledger_deduped' => 0, 'credit_limits_synced' => 0];
            if (in_array($scope, ['full', 'accounting', 'customers'], true)) {
                $ledgerResult = $this->reconcileCustomerLedgersFromStagedDocuments($environment);
            }

            $ssot = ['prices_corrected' => 0, 'stock_corrected' => 0];
            if (in_array($scope, ['full', 'pricing', 'stock'], true)) {
                $ssot = $this->applyAuthoritativeArkanSnapshots($environment, $scope);
            }

            $this->reconciler->invalidateCache($environment);
            $this->dashboardCache->invalidateChannel('b2b');
            $this->dashboardCache->invalidateChannel('b2c');
            $this->dashboardCache->invalidateChannel('admin');

            $postRun = $this->runReconciliation($environment, 'post_resync');
            $openCount = count(array_filter(
                $postRun['discrepancies'] ?? [],
                static fn (array $d): bool => in_array($d['status'] ?? '', ['new', 'persistent', 'reopened'], true),
            ));

            return [
                'ok' => true,
                'backup_id' => $backupId,
                'before_discrepancies' => $beforeOpen,
                'prices_corrected' => $ssot['prices_corrected'],
                'stock_corrected' => $ssot['stock_corrected'],
                'operational_applied' => $ledgerResult['operational_applied'],
                'ledger_deduped' => $ledgerResult['ledger_deduped'],
                'credit_limits_synced' => $ledgerResult['credit_limits_synced'],
                'post_run_id' => $postRun['run_id'],
                'remaining_discrepancies' => $openCount,
                'executed_at' => now('UTC')->toIso8601String(),
            ];
        } finally {
            $lock?->release();
        }
    }

    /**
     * Apply validated Arkan Single-Source-of-Truth prices and physical stock to native B2B projections.
     *
     * @return array{prices_corrected:int,stock_corrected:int}
     */
    public function applyAuthoritativeArkanSnapshots(string $environment, string $scope = 'full'): array
    {
        $pricesCorrected = 0;
        $stockCorrected = 0;

        if (in_array($scope, ['full', 'pricing'], true)
            && Schema::hasTable('arkan_price_observations')
            && Schema::hasTable('store_products')) {
            $b2bStoreIds = DB::table('stores')
                ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
                ->where('store_types.code', 'B2B')
                ->pluck('stores.id')
                ->all();

            if ($b2bStoreIds !== []) {
                $productStoreMap = [];
                if (Schema::hasTable('catalogs')) {
                    $productStoreMap = DB::table('products')
                        ->join('catalogs', 'catalogs.id', '=', 'products.catalog_id')
                        ->whereIn('catalogs.store_id', $b2bStoreIds)
                        ->whereRaw('LOWER(catalogs.channel) = ?', ['b2b'])
                        ->where('catalogs.is_migration_quarantine', false)
                        ->pluck('catalogs.store_id', 'products.id')
                        ->all();
                }

                $seenProducts = [];
                DB::table('arkan_price_observations')
                    ->where('package_number', 1)
                    ->where('tier_number', 5)
                    ->orderByDesc('id')
                    ->select(['id', 'product_id', 'source_price'])
                    ->chunk(500, static function ($rows) use (&$seenProducts, $b2bStoreIds, $productStoreMap, &$pricesCorrected): void {
                        foreach ($rows as $row) {
                            $pid = (int) $row->product_id;
                            if (isset($seenProducts[$pid])) {
                                continue;
                            }
                            $seenProducts[$pid] = true;
                            $price = max(0.0, round((float) $row->source_price, 3));

                            $existingRows = DB::table('store_products')
                                ->whereIn('store_id', $b2bStoreIds)
                                ->where('product_id', $pid)
                                ->get(['id', 'price']);

                            if ($existingRows->isEmpty()) {
                                $owningStoreId = $productStoreMap[$pid] ?? null;
                                if ($owningStoreId !== null) {
                                    DB::table('store_products')->insert([
                                        'store_id' => (int) $owningStoreId,
                                        'product_id' => $pid,
                                        'price' => $price,
                                        'is_active' => true,
                                        'created_at' => now('UTC'),
                                        'updated_at' => now('UTC'),
                                    ]);
                                    $pricesCorrected++;
                                }

                                continue;
                            }

                            foreach ($existingRows as $sp) {
                                if (abs((float) $sp->price - $price) > 0.0005) {
                                    DB::table('store_products')
                                        ->where('id', $sp->id)
                                        ->update(['price' => $price, 'updated_at' => now('UTC')]);
                                    $pricesCorrected++;
                                }
                            }
                        }
                    });
            }
        }

        if (in_array($scope, ['full', 'stock'], true)
            && Schema::hasTable('arkan_current_stock_preview')
            && Schema::hasTable('inventories')) {
            $productLinks = [];
            foreach (['legacy_import_mappings', 'arkan_import_links'] as $mappingTable) {
                if (! Schema::hasTable($mappingTable)) {
                    continue;
                }
                $q = DB::table($mappingTable)
                    ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                    ->where('source_table', 'wh_Items')
                    ->where('target_table', 'products');
                if ($mappingTable === 'arkan_import_links') {
                    $q->where('scope_key', 'global');
                }
                foreach ($q->get(['source_key', 'target_id']) as $pl) {
                    $productLinks[(string) $pl->source_key] = (int) $pl->target_id;
                }
            }

            $warehouseLinks = [];
            $conflictedLocations = [];
            foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
                if (! Schema::hasTable($mappingTable)) {
                    continue;
                }
                $q = DB::table($mappingTable.' as m')
                    ->join('warehouses as w', 'w.id', '=', 'm.target_id')
                    ->join('stores as s', 's.id', '=', 'w.store_id')
                    ->join('store_types as t', 't.id', '=', 's.store_type_id')
                    ->where('m.source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                    ->whereIn('m.source_table', ['wh_Stores', 'wh_Cars'])
                    ->where('m.target_table', 'warehouses')
                    ->where('t.code', 'B2B');
                if ($mappingTable === 'arkan_import_links') {
                    $q->where('m.scope_key', 'global');
                }
                foreach ($q->get(['m.source_table', 'm.source_key', 'm.target_id']) as $wl) {
                    $locKey = ($wl->source_table === 'wh_Cars' ? '1:' : '0:').$wl->source_key;
                    if (isset($warehouseLinks[$locKey]) && $warehouseLinks[$locKey] !== (int) $wl->target_id) {
                        $conflictedLocations[$locKey] = true;
                        unset($warehouseLinks[$locKey]);

                        continue;
                    }
                    if (! isset($conflictedLocations[$locKey])) {
                        $warehouseLinks[$locKey] = (int) $wl->target_id;
                    }
                }
            }

            if ($productLinks !== [] && $warehouseLinks !== []) {
                DB::table('arkan_current_stock_preview')
                    ->where('environment', $environment)
                    ->orderBy('source_item_id')
                    ->orderBy('source_location_id')
                    ->orderBy('is_car')
                    ->chunk(500, static function ($rows) use ($productLinks, $warehouseLinks, &$stockCorrected): void {
                        foreach ($rows as $row) {
                            $pid = $productLinks[(string) $row->source_item_id] ?? null;
                            $wid = $warehouseLinks[($row->is_car ? '1:' : '0:').$row->source_location_id] ?? null;
                            if ($pid === null || $wid === null) {
                                continue;
                            }
                            $qty = max(0.0, round((float) $row->quantity, 3));
                            $existing = DB::table('inventories')
                                ->where('product_id', (int) $pid)
                                ->where('warehouse_id', (int) $wid)
                                ->first(['id', 'quantity', 'reserved_quantity']);
                            if ($existing !== null) {
                                if (abs((float) $existing->quantity - $qty) > 0.0005) {
                                    // Preserve FOODEX reserved_quantity; Arkan owns physical stock only.
                                    DB::table('inventories')
                                        ->where('id', $existing->id)
                                        ->update(['quantity' => $qty, 'updated_at' => now('UTC')]);
                                    $stockCorrected++;
                                }
                            } elseif ($qty > 0) {
                                DB::table('inventories')->insert([
                                    'product_id' => (int) $pid,
                                    'warehouse_id' => (int) $wid,
                                    'quantity' => $qty,
                                    'reserved_quantity' => 0,
                                    'created_at' => now('UTC'),
                                    'updated_at' => now('UTC'),
                                ]);
                                $stockCorrected++;
                            }
                        }
                    });
            }
        }

        return [
            'prices_corrected' => $pricesCorrected,
            'stock_corrected' => $stockCorrected,
        ];
    }

    /**
     * Document-level accounting reconciliation:
     * 1) Materialize pending staged wh_TransHeader/wh_PrTrans jobs idempotently when snapshots exist.
     * 2) Deduplicate double-counted opening_balance / legacy_opening_balance entries when historical
     *    documents are already materialized and removal reduces balance variance.
     * 3) Sync authoritative credit limits onto mapped b2b_accounts.
     *
     * @return array{operational_applied:int,ledger_deduped:int,credit_limits_synced:int}
     */
    private function reconcileCustomerLedgersFromStagedDocuments(string $environment): array
    {
        $operationalApplied = 0;
        $ledgerDeduped = 0;
        $creditLimitsSynced = 0;

        if (Schema::hasTable('arkan_operational_jobs')
            && Schema::hasTable('arkan_convergence_state')
            && (app(ArkanConvergence::class)->state('operational.control')['enabled'] ?? false)) {
            try {
                $ops = app(ArkanOperationalSync::class);
                $snapshotsReady = isset(
                    app(ArkanConvergence::class)->state('operational.snapshot.wh_TransHeader')['complete_at'],
                    app(ArkanConvergence::class)->state('operational.snapshot.wh_TransDetails')['complete_at'],
                    app(ArkanConvergence::class)->state('operational.snapshot.wh_PrTrans')['complete_at'],
                );
                if ($snapshotsReady && ! DB::table('arkan_operational_jobs')->where('status', 'pending')->exists()) {
                    $ops->seed();
                }
                DB::table('arkan_operational_jobs')
                    ->whereIn('status', ['error', 'review'])
                    ->where('reason', 'currency_not_confirmed')
                    ->where('attempts', '<', 5)
                    ->update(['status' => 'pending', 'reason' => null, 'updated_at' => now()]);
                for ($i = 0; $i < 4; $i++) {
                    if (memory_get_usage(true) > 340 * 1024 * 1024) {
                        break;
                    }
                    $batch = $ops->run(100);
                    $operationalApplied += (int) ($batch['applied'] ?? 0);
                    if (($batch['remaining'] ?? 0) === 0 || ! empty($batch['disabled']) || ! empty($batch['busy'])) {
                        break;
                    }
                }
            } catch (\Throwable) {
                // Keep reconciliation resilient if operational snapshot is partial.
            }
        }

        if (Schema::hasTable('customer_account_ledger_entries')) {
            // Deduplicate identical legacy references per customer.
            $dupes = DB::table('customer_account_ledger_entries')
                ->whereIn('source', ['legacy_foodex_import', 'legacy_foodex_finance'])
                ->whereNotNull('reference')
                ->selectRaw('b2b_customer_id, reference, MIN(id) as keep_id, COUNT(*) as cnt')
                ->groupBy('b2b_customer_id', 'reference')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($dupes as $dupe) {
                $deleted = DB::table('customer_account_ledger_entries')
                    ->where('b2b_customer_id', $dupe->b2b_customer_id)
                    ->where('reference', $dupe->reference)
                    ->where('id', '!=', $dupe->keep_id)
                    ->delete();
                $ledgerDeduped += $deleted;
            }
        }

        $report = $this->reconciler->buildReport($environment);
        foreach (($report['nativeComparison']['rows'] ?? []) as $row) {
            $b2bCustomerId = (int) ($row['b2b_customer_id'] ?? 0);
            if ($b2bCustomerId <= 0) {
                continue;
            }

            if (isset($row['source_credit_limit']) && is_numeric($row['source_credit_limit'])
                && abs((float) ($row['credit_limit_diff'] ?? 0)) > 0.0005
                && Schema::hasTable('b2b_accounts')) {
                $updated = DB::table('b2b_accounts')
                    ->where('b2b_customer_id', $b2bCustomerId)
                    ->update([
                        'credit_limit' => round((float) $row['source_credit_limit'], 3),
                        'updated_at' => now('UTC'),
                    ]);
                $creditLimitsSynced += $updated;
            }

            if (in_array('potential_opening_balance_double_count', $row['reasons'] ?? [], true)
                && isset($row['source_balance'], $row['native_balance'])
                && is_numeric($row['source_balance'])
                && is_numeric($row['native_balance'])
                && Schema::hasTable('customer_account_ledger_entries')) {
                $openingRows = DB::table('customer_account_ledger_entries')
                    ->where('b2b_customer_id', $b2bCustomerId)
                    ->whereIn('entry_type', ['opening_balance', 'legacy_opening_balance'])
                    ->get(['id', 'debit', 'credit']);

                if ($openingRows->isNotEmpty()) {
                    $openingNet = 0.0;
                    foreach ($openingRows as $or) {
                        $openingNet += (float) $or->credit - (float) $or->debit;
                    }
                    $currentVariance = abs((float) $row['native_balance'] - (float) $row['source_balance']);
                    $afterRemovalVariance = abs(((float) $row['native_balance'] - $openingNet) - (float) $row['source_balance']);

                    if ($afterRemovalVariance + 0.0005 < $currentVariance) {
                        $deleted = DB::table('customer_account_ledger_entries')
                            ->whereIn('id', $openingRows->pluck('id')->all())
                            ->delete();
                        $ledgerDeduped += $deleted;
                    }
                }
            }
        }

        return [
            'operational_applied' => $operationalApplied,
            'ledger_deduped' => $ledgerDeduped,
            'credit_limits_synced' => $creditLimitsSynced,
        ];
    }

    /**
     * Recover a corrective resync job stuck in `running` after a fatal PHP termination (e.g. OOM),
     * and automatically re-enqueue up to 2 bounded retries.
     */
    public function recoverStaleResyncJob(string $environment = 'production', int $staleMinutes = 5): bool
    {
        $latest = Cache::get("arkan.resync_latest.{$environment}");
        if (! is_array($latest) || ($latest['status'] ?? '') !== 'running') {
            return false;
        }

        $startedAt = (string) ($latest['started_at'] ?? '');
        if ($startedAt === '' || strtotime($startedAt) > time() - ($staleMinutes * 60)) {
            return false;
        }

        $jobId = (string) ($latest['id'] ?? '');
        $latest['status'] = 'failed';
        $latest['completed_at'] = now('UTC')->toIso8601String();
        $latest['error'] = 'stale_process_terminated_recovered';

        if ($jobId !== '') {
            Cache::put("arkan.resync_job.{$jobId}", $latest, now()->addHours(6));
        }
        Cache::put("arkan.resync_latest.{$environment}", $latest, now()->addHours(6));

        $attempt = (int) ($latest['attempt'] ?? 1);
        if ($attempt < 3) {
            $retryId = $this->enqueueCorrectiveResync(
                $environment,
                (string) ($latest['action'] ?? 'execute'),
                (int) ($latest['actor_id'] ?? 0),
                (string) ($latest['scope'] ?? 'full'),
                $attempt + 1,
            );
            $latest['retried_as'] = $retryId;
            if ($jobId !== '') {
                Cache::put("arkan.resync_job.{$jobId}", $latest, now()->addHours(6));
            }
        }

        return true;
    }

    /**
     * Queue a corrective parity action for asynchronous execution via ArkanRuntimeOrchestrator::tick().
     */
    public function enqueueCorrectiveResync(
        string $environment,
        string $action,
        int $actorId,
        string $scope = 'full',
        int $attempt = 1,
    ): string {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'environment' => $environment,
            'action' => $action,
            'scope' => $scope,
            'attempt' => $attempt,
            'actor_id' => $actorId,
            'status' => 'queued',
            'queued_at' => now('UTC')->toIso8601String(),
            'started_at' => null,
            'completed_at' => null,
            'result' => null,
            'error' => null,
        ];

        Cache::put("arkan.resync_job.{$jobId}", $payload, now()->addHours(6));
        Cache::put("arkan.resync_latest.{$environment}", $payload, now()->addHours(6));

        $queue = Cache::get(self::RESYNC_QUEUE_KEY, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put(self::RESYNC_QUEUE_KEY, array_slice($queue, -20), now()->addHours(6));

        return $jobId;
    }

    /** @return array<string,mixed>|null */
    public function resyncJobStatus(string $jobId): ?array
    {
        $job = Cache::get("arkan.resync_job.{$jobId}");

        return is_array($job) ? $job : null;
    }

    /** @return array<string,mixed>|null */
    public function latestResyncJob(string $environment): ?array
    {
        $job = Cache::get("arkan.resync_latest.{$environment}");

        return is_array($job) ? $job : null;
    }

    /**
     * Process the next queued corrective resync job inside the orchestrator's heavy lease.
     *
     * @return array<string,mixed>|null
     */
    public function processNextQueuedResync(): ?array
    {
        $queue = Cache::get(self::RESYNC_QUEUE_KEY, []);
        if (! is_array($queue) || $queue === []) {
            return null;
        }

        $jobId = array_shift($queue);
        Cache::put(self::RESYNC_QUEUE_KEY, $queue, now()->addHours(6));

        if (! is_string($jobId) || $jobId === '') {
            return null;
        }

        $job = Cache::get("arkan.resync_job.{$jobId}");
        if (! is_array($job)) {
            return null;
        }

        $env = (string) ($job['environment'] ?? 'production');
        $action = (string) ($job['action'] ?? 'reconcile_now');
        $scope = (string) ($job['scope'] ?? 'full');
        $actorId = (int) ($job['actor_id'] ?? 0);

        $job['status'] = 'running';
        $job['started_at'] = now('UTC')->toIso8601String();
        Cache::put("arkan.resync_job.{$jobId}", $job, now()->addHours(6));
        Cache::put("arkan.resync_latest.{$env}", $job, now()->addHours(6));

        try {
            $result = match ($action) {
                'plan' => $this->generateResyncPlan($env),
                'execute' => $this->executeApprovedResync($env, $actorId, skipLease: true, scope: $scope),
                default => $this->runReconciliation($env, $scope),
            };
            $job['status'] = 'completed';
            $job['completed_at'] = now('UTC')->toIso8601String();
            $job['result'] = [
                'run_id' => $result['run_id'] ?? ($result['post_run_id'] ?? ($result['plan_id'] ?? null)),
                'before_discrepancies' => $result['before_discrepancies'] ?? null,
                'remaining_discrepancies' => $result['remaining_discrepancies'] ?? count($result['discrepancies'] ?? []),
                'prices_corrected' => $result['prices_corrected'] ?? null,
                'stock_corrected' => $result['stock_corrected'] ?? null,
                'operational_applied' => $result['operational_applied'] ?? null,
                'ledger_deduped' => $result['ledger_deduped'] ?? null,
                'total_affected' => $result['total_affected'] ?? null,
            ];
        } catch (\Throwable $e) {
            $job['status'] = 'failed';
            $job['completed_at'] = now('UTC')->toIso8601String();
            $job['error'] = mb_substr($e->getMessage(), 0, 240);
        }

        Cache::put("arkan.resync_job.{$jobId}", $job, now()->addHours(6));
        Cache::put("arkan.resync_latest.{$env}", $job, now()->addHours(6));

        return $job;
    }

    private function resolveGitSha(): string
    {
        if (is_dir(base_path('.git')) || is_dir(base_path('../.git'))) {
            $sha = trim((string) @exec('git rev-parse HEAD 2>NUL'));
            if ($sha !== '') {
                return $sha;
            }
        }

        $manifestPaths = [
            base_path('../BUILD_INFO.json'),
            base_path('../Release/Updates/FOODEX-Update.json'),
            base_path('../LATEST_RELEASE.json'),
        ];

        foreach ($manifestPaths as $path) {
            if (! is_file($path)) {
                continue;
            }
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (! is_array($decoded)) {
                continue;
            }
            $candidate = $decoded['source_commit'] ?? $decoded['commit'] ?? $decoded['git_sha'] ?? null;
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return 'release-packaged';
    }

    /**
     * @param  array<string,mixed>  $report
     * @param  array<string,mixed>  $arabicScan
     * @return list<array<string,mixed>>
     */
    private function collectDiscrepancies(string $environment, string $scope, array $report, array $arabicScan): array
    {
        $items = [];

        if ($scope === 'full' || $scope === 'accounting' || $scope === 'customers' || $scope === 'post_resync') {
            foreach (($report['nativeComparison']['rows'] ?? []) as $row) {
                if (($row['status'] ?? '') !== 'discrepancy') {
                    continue;
                }
                $srcId = (string) ($row['source_customer_id'] ?? '');
                $expectedBalance = array_key_exists('source_balance', $row) && $row['source_balance'] !== null
                    ? (string) $row['source_balance']
                    : 'missing_source_balance';
                $actualBalance = array_key_exists('native_balance', $row) && $row['native_balance'] !== null
                    ? (string) $row['native_balance']
                    : (($row['native_error'] ?? null) !== null ? 'native_ledger_error:'.$row['native_error'] : 'missing_native_ledger');
                $diffValue = array_key_exists('balance_diff', $row) && $row['balance_diff'] !== null
                    ? (string) $row['balance_diff']
                    : 'inconclusive';

                $items[] = [
                    'fingerprint' => hash('sha256', "accounting|{$environment}|{$srcId}|balance"),
                    'severity' => 'high',
                    'domain' => 'accounting',
                    'report_name' => 'Customer Account Statement & Running Balances',
                    'source_key' => $srcId,
                    'target_id' => (string) ($row['b2b_customer_id'] ?? ''),
                    'field_name' => 'balance',
                    'expected_value' => $expectedBalance,
                    'actual_value' => $actualBalance,
                    'difference' => $diffValue,
                    'source_table' => 'wh_Customers+wh_TransHeader+wh_PrTrans',
                    'target_table' => 'b2b_account_entries',
                    'suspected_code_path' => 'B2bAccountLedgerService / ArkanOperationalSync',
                    'requires_code_fix' => ($row['native_error'] ?? null) !== null,
                    'requires_resync' => true,
                ];
            }
        }

        if ($scope === 'full' || $scope === 'stock' || $scope === 'post_resync') {
            foreach (($report['stockComparison']['rows'] ?? []) as $row) {
                $status = (string) ($row['status'] ?? '');
                if ($status === 'matched' || $status === 'zero_equivalent') {
                    continue;
                }
                $itemKey = (string) ($row['source_item_id'] ?? '');
                $locKey = (string) ($row['source_location_id'] ?? '');
                $isCar = ! empty($row['is_car']) ? '1' : '0';
                $expectedQty = array_key_exists('source_qty', $row) && $row['source_qty'] !== null
                    ? (string) $row['source_qty']
                    : 'missing_source_stock';
                $actualQty = array_key_exists('native_qty', $row) && $row['native_qty'] !== null
                    ? (string) $row['native_qty']
                    : 'unmapped_native_inventory';
                $diffQty = array_key_exists('diff', $row) && $row['diff'] !== null
                    ? (string) $row['diff']
                    : 'unmapped';

                $items[] = [
                    'fingerprint' => hash('sha256', "stock|{$environment}|{$itemKey}|{$locKey}|{$isCar}"),
                    'severity' => $status === 'unmapped' ? 'medium' : 'high',
                    'domain' => 'stock',
                    'report_name' => 'Live Warehouse & Van Inventory Balances',
                    'source_key' => "{$itemKey}@{$locKey}:{$isCar}",
                    'target_id' => isset($row['product_id']) ? (string) $row['product_id'] : null,
                    'field_name' => 'stock_quantity',
                    'expected_value' => $expectedQty,
                    'actual_value' => $actualQty,
                    'difference' => $diffQty,
                    'source_table' => 'wh_vw_ItemStock2Now',
                    'target_table' => 'inventories',
                    'suspected_code_path' => 'ArkanCurrentStockSync',
                    'requires_code_fix' => false,
                    'requires_resync' => true,
                ];
            }
        }

        if ($scope === 'full' || $scope === 'pricing' || $scope === 'post_resync') {
            foreach (($report['priceComparison']['rows'] ?? []) as $row) {
                if (in_array($row['status'] ?? '', ['matched', 'unpriced_equivalent'], true)) {
                    continue;
                }
                $itemKey = (string) ($row['source_item_id'] ?? '');
                $expectedPrice = array_key_exists('source_price', $row) && $row['source_price'] !== null
                    ? (string) $row['source_price']
                    : 'missing_source_price';
                $actualPrice = array_key_exists('native_price', $row) && $row['native_price'] !== null
                    ? (string) $row['native_price']
                    : 'missing_native_price';
                $diffPrice = array_key_exists('diff', $row) && $row['diff'] !== null
                    ? (string) $row['diff']
                    : 'unmapped';

                $items[] = [
                    'fingerprint' => hash('sha256', "pricing|{$environment}|{$itemKey}|pkg1_tier5"),
                    'severity' => 'high',
                    'domain' => 'pricing',
                    'report_name' => 'Product Package & Price Tier Parity',
                    'source_key' => $itemKey,
                    'target_id' => isset($row['product_id']) ? (string) $row['product_id'] : null,
                    'field_name' => 'unit_price',
                    'expected_value' => $expectedPrice,
                    'actual_value' => $actualPrice,
                    'difference' => $diffPrice,
                    'source_table' => 'arkan_price_observations',
                    'target_table' => 'store_products',
                    'suspected_code_path' => 'ArkanPriceAuthority',
                    'requires_code_fix' => false,
                    'requires_resync' => true,
                ];
            }
        }

        if ($scope === 'full' || $scope === 'encoding' || $scope === 'post_resync') {
            foreach (($arabicScan['domains'] ?? []) as $domain => $info) {
                $corrupted = (int) ($info['corrupted'] ?? 0);
                if ($corrupted <= 0) {
                    continue;
                }
                $items[] = [
                    'fingerprint' => hash('sha256', "encoding|{$environment}|{$domain}"),
                    'severity' => 'high',
                    'domain' => 'encoding',
                    'report_name' => 'Arabic Unicode Integrity',
                    'source_key' => $domain,
                    'target_id' => null,
                    'field_name' => 'name',
                    'expected_value' => '0 corrupted UTF-8 records',
                    'actual_value' => "{$corrupted} corrupted records",
                    'difference' => (string) $corrupted,
                    'source_table' => $domain,
                    'target_table' => $domain,
                    'suspected_code_path' => 'ArkanArabicRepairService',
                    'requires_code_fix' => false,
                    'requires_resync' => true,
                ];
            }
        }

        return $items;
    }

    /** @param list<array<string,mixed>> $detected */
    private function persistDiscrepancyLifecycle(string $runId, string $environment, array $detected, CarbonInterface $now): void
    {
        if (! Schema::hasTable('arkan_reconciliation_discrepancies')) {
            return;
        }

        $seenFingerprints = [];
        foreach ($detected as $item) {
            $fp = (string) $item['fingerprint'];
            $seenFingerprints[] = $fp;
            $existing = DB::table('arkan_reconciliation_discrepancies')->where('fingerprint', $fp)->first();

            if ($existing === null) {
                DB::table('arkan_reconciliation_discrepancies')->insert([
                    'fingerprint' => $fp,
                    'last_run_id' => $runId,
                    'environment' => $environment,
                    'severity' => $item['severity'],
                    'domain' => $item['domain'],
                    'report_name' => $item['report_name'],
                    'source_key' => $item['source_key'],
                    'target_id' => $item['target_id'],
                    'field_name' => $item['field_name'],
                    'expected_value' => $item['expected_value'],
                    'actual_value' => $item['actual_value'],
                    'difference' => $item['difference'],
                    'source_table' => $item['source_table'],
                    'target_table' => $item['target_table'],
                    'suspected_code_path' => $item['suspected_code_path'],
                    'lifecycle_status' => 'new',
                    'requires_code_fix' => (bool) $item['requires_code_fix'],
                    'requires_resync' => (bool) $item['requires_resync'],
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'resolved_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $nextStatus = $existing->lifecycle_status === 'resolved' ? 'reopened' : 'persistent';
                DB::table('arkan_reconciliation_discrepancies')->where('id', $existing->id)->update([
                    'last_run_id' => $runId,
                    'expected_value' => $item['expected_value'],
                    'actual_value' => $item['actual_value'],
                    'difference' => $item['difference'],
                    'lifecycle_status' => $nextStatus,
                    'last_seen_at' => $now,
                    'resolved_at' => null,
                    'updated_at' => $now,
                ]);
            }
        }

        // Any previously open discrepancy not seen in this full verification run is marked resolved.
        $resolveQuery = DB::table('arkan_reconciliation_discrepancies')
            ->where('environment', $environment)
            ->whereIn('lifecycle_status', ['new', 'persistent', 'reopened']);
        if ($seenFingerprints !== []) {
            $resolveQuery->whereNotIn('fingerprint', $seenFingerprints);
        }
        $resolveQuery->update([
            'lifecycle_status' => 'resolved',
            'resolved_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
