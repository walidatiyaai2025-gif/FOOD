<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 9-Step Idempotent Initial Import Wizard:
 * Connection Check -> Source Discovery -> Data Preview -> Mapping -> Validation
 * -> Backup -> Import -> Reconciliation -> Finish.
 */
final class ArkanImportWizardService
{
    public const STEPS = [
        'connection_check',
        'source_discovery',
        'data_preview',
        'mapping',
        'validation',
        'backup',
        'import',
        'reconciliation',
        'finish',
    ];

    public const ENTITY_CONFIG = [
        'categories' => ['table' => 'wh_ItemGroups', 'target' => 'categories'],
        'sub_categories' => ['table' => 'wh_ItemSubGroups', 'target' => 'categories'],
        'price_tiers' => ['table' => 'wh_PriceTypes', 'target' => 'b2b_price_tiers'],
        'warehouses' => ['table' => 'wh_Stores', 'target' => 'warehouses'],
        'cars' => ['table' => 'wh_Cars', 'target' => 'warehouses'],
        'products' => ['table' => 'wh_Items', 'target' => 'products'],
        'barcodes' => ['table' => 'wh_ItemBarCodes', 'target' => 'product_selling_units'],
        'customer_item_prices' => ['table' => 'wh_CustomerItemsPrice', 'target' => 'arkan_customer_item_prices'],
        'customers' => ['table' => 'wh_Customers', 'target' => 'customers'],
        'representatives' => ['table' => 'wh_SalesReps', 'target' => 'arkan_sales_representatives'],
    ];

    public function __construct(
        private readonly ArkanGateService $gate,
        private readonly ArkanReadinessService $readiness,
        private readonly ArkanAdditiveMaterializer $materializer,
        private readonly ArkanReconciliationService $reconciler,
    ) {}

    public function latestRun(?string $environment = null): ?array
    {
        if (! Schema::hasTable('arkan_import_wizard_runs')) {
            return null;
        }

        $query = DB::table('arkan_import_wizard_runs')->orderByDesc('created_at');
        if ($environment !== null) {
            $query->where('environment', $environment);
        }
        $row = $query->first();

        return $row === null ? null : $this->hydrateRun($row);
    }

    public function getRun(string $runId): array
    {
        $row = DB::table('arkan_import_wizard_runs')->where('id', $runId)->first();
        if ($row === null) {
            throw new RuntimeException('Import wizard run not found.');
        }

        return $this->hydrateRun($row);
    }

    public function startOrCreate(string $environment, int $actorId, array $mappingConfig = []): array
    {
        $active = DB::table('arkan_import_wizard_runs')
            ->where('environment', $environment)
            ->whereIn('status', ['running'])
            ->first();
        if ($active !== null) {
            throw new RuntimeException(__('arkan_integration.wizard_concurrent_blocked'));
        }

        $id = (string) Str::uuid();
        $steps = array_fill_keys(self::STEPS, 'pending');
        $steps['connection_check'] = 'in_progress';

        DB::table('arkan_import_wizard_runs')->insert([
            'id' => $id,
            'environment' => $environment,
            'store_id' => isset($mappingConfig['store_id']) ? (int) $mappingConfig['store_id'] : null,
            'catalog_id' => isset($mappingConfig['catalog_id']) ? (int) $mappingConfig['catalog_id'] : null,
            'unit_id' => isset($mappingConfig['unit_id']) ? (int) $mappingConfig['unit_id'] : null,
            'actor_id' => $actorId,
            'status' => 'ready',
            'current_step' => 'connection_check',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'preview_summary' => json_encode($this->computePreviewCounts($environment), JSON_THROW_ON_ERROR),
            'mapping_config' => json_encode($mappingConfig, JSON_THROW_ON_ERROR),
            'cursor_state' => json_encode([], JSON_THROW_ON_ERROR),
            'result_summary' => json_encode([], JSON_THROW_ON_ERROR),
            'progress_percent' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->getRun($id);
    }

    public function computePreviewCounts(string $environment): array
    {
        return Cache::remember("arkan.preview_counts.{$environment}", 300, function () use ($environment): array {
            $counts = [];
            $conflictsByTable = Schema::hasTable('arkan_import_conflicts')
                ? DB::table('arkan_import_conflicts')
                    ->where('scope_key', 'global')
                    ->select('source_table')
                    ->selectRaw('COUNT(*) as total')
                    ->groupBy('source_table')
                    ->pluck('total', 'source_table')
                    ->all()
                : [];

            foreach (self::ENTITY_CONFIG as $entity => $meta) {
                $sourceTable = $meta['table'];
                $available = Schema::hasTable('arkan_preview_rows')
                    ? DB::table('arkan_preview_rows')
                        ->where('environment', $environment)
                        ->where('source_table', $sourceTable)
                        ->count()
                    : 0;

                $mapped = 0;
                if ($sourceTable === 'wh_CustomerItemsPrice' && Schema::hasTable('arkan_customer_item_prices')) {
                    $mapped = DB::table('arkan_customer_item_prices')->where('environment', $environment)->count();
                } elseif ($sourceTable === 'wh_SalesReps' && Schema::hasTable('arkan_sales_representatives')) {
                    $mapped = DB::table('arkan_sales_representatives')->count();
                } else {
                    $linkCount = Schema::hasTable('arkan_import_links')
                        ? DB::table('arkan_import_links')
                            ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                            ->where('source_table', $sourceTable)
                            ->where('target_table', $meta['target'])
                            ->where('scope_key', 'global')
                            ->count()
                        : 0;
                    $legacyCount = Schema::hasTable('legacy_import_mappings')
                        ? DB::table('legacy_import_mappings')
                            ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                            ->where('source_table', $sourceTable)
                            ->where('target_table', $meta['target'])
                            ->count()
                        : 0;
                    $mapped = max($linkCount, $legacyCount);
                }

                $existing = min($available, $mapped);
                $conflicts = (int) ($conflictsByTable[$sourceTable] ?? 0);
                $new = max(0, $available - $existing - $conflicts);

                $counts[$entity] = [
                    'source_table' => $sourceTable,
                    'available' => $available,
                    'new' => $new,
                    'existing' => $existing,
                    'conflicts' => $conflicts,
                ];
            }

            // Current stock snapshot preview (wh_vw_ItemStock2Now)
            $stockCount = Schema::hasTable('arkan_current_stock_preview')
                ? DB::table('arkan_current_stock_preview')->where('environment', $environment)->count()
                : 0;
            $counts['current_stock'] = [
                'source_table' => 'wh_vw_ItemStock2Now',
                'available' => $stockCount,
                'new' => $stockCount,
                'existing' => 0,
                'conflicts' => 0,
            ];

            return $counts;
        });
    }

    public function invalidatePreviewCountsCache(string $environment): void
    {
        Cache::forget("arkan.preview_counts.{$environment}");
    }

    public function executeStep(string $runId, string $step, array $payload = []): array
    {
        $run = $this->getRun($runId);
        $env = $run['environment'];
        $steps = $run['step_states'];

        return match ($step) {
            'connection_check' => $this->stepConnectionCheck($run, $steps),
            'source_discovery' => $this->stepSourceDiscovery($run, $steps),
            'data_preview' => $this->stepDataPreview($run, $steps),
            'mapping' => $this->stepMapping($run, $steps, $payload),
            'validation' => $this->stepValidation($run, $steps),
            'backup' => $this->stepBackup($run, $steps),
            'import' => $this->stepImport($run, $steps, (int) ($payload['batch_limit'] ?? 200)),
            'reconciliation' => $this->stepReconciliation($run, $steps),
            'finish' => $this->stepFinish($run, $steps),
            default => throw new RuntimeException('Invalid wizard step.'),
        };
    }

    public function pause(string $runId): array
    {
        DB::table('arkan_import_wizard_runs')->where('id', $runId)->update([
            'status' => 'paused',
            'paused_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->getRun($runId);
    }

    public function resume(string $runId): array
    {
        $run = $this->getRun($runId);
        if (! in_array($run['status'], ['paused', 'failed', 'ready'], true)) {
            return $run;
        }

        DB::table('arkan_import_wizard_runs')->where('id', $runId)->update([
            'status' => 'ready',
            'paused_at' => null,
            'last_error' => null,
            'updated_at' => now(),
        ]);

        return $this->executeStep($runId, 'import');
    }

    public function retryFailed(string $runId): array
    {
        $run = $this->getRun($runId);
        $failedItems = DB::table('arkan_import_wizard_items')
            ->where('wizard_run_id', $runId)
            ->where('status', 'failed')
            ->get();

        if ($failedItems->isEmpty()) {
            return $run;
        }

        $storeId = (int) ($run['store_id'] ?? 0);
        $catalogId = $run['catalog_id'];
        $unitId = $run['unit_id'];

        $retried = 0;
        $stillFailed = 0;
        foreach ($failedItems as $item) {
            $domain = (string) $item->domain;
            $sourceTable = self::ENTITY_CONFIG[$domain]['table'] ?? null;
            if ($sourceTable === null) {
                continue;
            }
            $raw = DB::table('arkan_preview_rows')
                ->where('environment', $run['environment'])
                ->where('source_table', $sourceTable)
                ->where('source_id', $item->source_id)
                ->value('payload');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                $stillFailed++;

                continue;
            }

            try {
                $materializerDomain = $domain === 'sub_categories' ? 'categories' : $domain;
                $res = $this->materializer->apply($materializerDomain, [$decoded], $storeId, $catalogId, $unitId);
                if (($res['conflicts']) > 0) {
                    $stillFailed++;
                    DB::table('arkan_import_wizard_items')->where('id', $item->id)->update([
                        'attempts' => (int) $item->attempts + 1,
                        'updated_at' => now(),
                    ]);
                } else {
                    $retried++;
                    DB::table('arkan_import_wizard_items')->where('id', $item->id)->update([
                        'status' => ($res['created']) > 0 ? 'imported' : 'linked',
                        'error_code' => null,
                        'error_message' => null,
                        'attempts' => (int) $item->attempts + 1,
                        'updated_at' => now(),
                    ]);
                }
            } catch (Throwable $e) {
                $stillFailed++;
                DB::table('arkan_import_wizard_items')->where('id', $item->id)->update([
                    'error_code' => class_basename($e),
                    'error_message' => mb_substr($e->getMessage(), 0, 220),
                    'attempts' => (int) $item->attempts + 1,
                    'updated_at' => now(),
                ]);
            }
        }

        $failedCount = DB::table('arkan_import_wizard_items')
            ->where('wizard_run_id', $runId)
            ->where('status', 'failed')
            ->count();
        DB::table('arkan_import_wizard_runs')->where('id', $runId)->update([
            'failed_records' => $failedCount,
            'processed_records' => DB::raw('processed_records + '.(int) $retried),
            'updated_at' => now(),
        ]);

        return $this->getRun($runId);
    }

    private function stepConnectionCheck(array $run, array $steps): array
    {
        $eval = $this->readiness->evaluate($run['environment'], runLiveProbe: true);
        if (($eval['connection_ok'] ?? false) !== true) {
            DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
                'last_error' => mb_substr((string) ($eval['connection_error'] ?? 'Connection failed'), 0, 240),
                'updated_at' => now(),
            ]);

            return $this->getRun($run['id']);
        }

        $steps['connection_check'] = 'completed';
        $steps['source_discovery'] = 'in_progress';
        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'current_step' => 'source_discovery',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 11.11,
            'last_error' => null,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepSourceDiscovery(array $run, array $steps): array
    {
        if (! $this->gate->allowsRealSourceTrials()) {
            throw new RuntimeException(__('arkan_integration.blocker_trials_unapproved'));
        }

        $eval = $this->readiness->evaluate($run['environment'], runLiveProbe: true);
        $steps['source_discovery'] = ($eval['connection_ok'] ?? false) ? 'completed' : 'failed';
        $steps['data_preview'] = 'in_progress';

        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'current_step' => 'data_preview',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 22.22,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepDataPreview(array $run, array $steps): array
    {
        $preview = $this->computePreviewCounts($run['environment']);
        $total = 0;
        foreach (['categories', 'sub_categories', 'price_tiers', 'warehouses', 'cars', 'products', 'barcodes', 'customer_item_prices', 'customers', 'representatives'] as $key) {
            $total += (int) ($preview[$key]['available'] ?? 0);
        }

        $steps['data_preview'] = 'completed';
        $steps['mapping'] = 'in_progress';
        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'current_step' => 'mapping',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'preview_summary' => json_encode($preview, JSON_THROW_ON_ERROR),
            'total_records' => $total,
            'progress_percent' => 33.33,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepMapping(array $run, array $steps, array $payload): array
    {
        $storeId = (int) ($payload['store_id'] ?? $run['store_id'] ?? 0);
        $catalogId = isset($payload['catalog_id']) && $payload['catalog_id'] !== '' ? (int) $payload['catalog_id'] : $run['catalog_id'];
        $unitId = isset($payload['unit_id']) && $payload['unit_id'] !== '' ? (int) $payload['unit_id'] : $run['unit_id'];

        $validStore = DB::table('stores')
            ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
            ->where('stores.id', $storeId)
            ->where('store_types.code', 'B2B')
            ->exists();
        if (! $validStore || ! $catalogId || ! $unitId) {
            throw new RuntimeException(__('arkan_integration.schedule_invalid_catalog'));
        }

        $steps['mapping'] = 'completed';
        $steps['validation'] = 'in_progress';
        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'store_id' => $storeId,
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
            'mapping_config' => json_encode(['store_id' => $storeId, 'catalog_id' => $catalogId, 'unit_id' => $unitId], JSON_THROW_ON_ERROR),
            'current_step' => 'validation',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 44.44,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepValidation(array $run, array $steps): array
    {
        $preview = $this->computePreviewCounts($run['environment']);
        $steps['validation'] = 'completed';
        $steps['backup'] = 'in_progress';

        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'preview_summary' => json_encode($preview, JSON_THROW_ON_ERROR),
            'current_step' => 'backup',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 55.55,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepBackup(array $run, array $steps): array
    {
        $snapshot = [
            'captured_at' => now('UTC')->toIso8601String(),
            'counts' => [
                'customers' => DB::table('customers')->count(),
                'products' => DB::table('products')->count(),
                'categories' => DB::table('categories')->count(),
                'warehouses' => DB::table('warehouses')->count(),
            ],
        ];
        $backupRef = 'WIZARD-BK-'.substr((string) $run['id'], 0, 8);
        app(ArkanConvergence::class)->save('wizard.backup.'.substr((string) $run['id'], 0, 12), $snapshot);

        $steps['backup'] = 'completed';
        $steps['import'] = 'in_progress';
        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'backup_ref' => $backupRef,
            'current_step' => 'import',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 66.66,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepImport(array $run, array $steps, int $batchLimit = 200): array
    {
        if (! $this->gate->allowsRealSourceTrials()) {
            throw new RuntimeException(__('arkan_integration.blocker_trials_unapproved'));
        }

        $lock = Cache::lock('arkan.wizard.active', 180);
        if (! $lock->get()) {
            throw new RuntimeException(__('arkan_integration.wizard_concurrent_blocked'));
        }

        try {
            $storeId = (int) ($run['store_id'] ?? 0);
            $catalogId = $run['catalog_id'];
            $unitId = $run['unit_id'];
            if ($storeId <= 0 || ! $catalogId || ! $unitId) {
                throw new RuntimeException(__('arkan_integration.schedule_invalid_catalog'));
            }

            DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
                'status' => 'running',
                'started_at' => $run['started_at'] ?? now(),
                'updated_at' => now(),
            ]);

            $cursors = $run['cursor_state'];
            $results = $run['result_summary'];
            $processedNow = 0;
            $domainOrder = [
                'categories',
                'sub_categories',
                'price_tiers',
                'warehouses',
                'cars',
                'products',
                'barcodes',
                'customer_item_prices',
                'customers',
                'representatives',
            ];

            $allDone = true;
            foreach ($domainOrder as $domain) {
                if ((bool) ($cursors[$domain.'_done'] ?? false)) {
                    continue;
                }

                // Honor Pause toggle issued between chunks.
                if (DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->value('status') === 'paused') {
                    return $this->getRun($run['id']);
                }

                $sourceTable = self::ENTITY_CONFIG[$domain]['table'];
                $afterId = (int) ($cursors[$domain] ?? 0);
                $rows = DB::table('arkan_preview_rows')
                    ->where('environment', $run['environment'])
                    ->where('source_table', $sourceTable)
                    ->where('source_id', '>', $afterId)
                    ->orderBy('source_id')
                    ->limit(max(20, min(500, $batchLimit)))
                    ->get(['source_id', 'payload']);

                if ($rows->isEmpty()) {
                    $cursors[$domain.'_done'] = true;

                    continue;
                }

                $materializerDomain = $domain === 'sub_categories' ? 'categories' : $domain;
                $results[$domain] ??= ['created' => 0, 'linked' => 0, 'skipped' => 0, 'conflicts' => 0, 'failed' => 0];

                foreach ($rows as $row) {
                    $cursors[$domain] = (int) $row->source_id;
                    $decoded = json_decode((string) $row->payload, true);
                    if (! is_array($decoded)) {
                        $results[$domain]['skipped']++;
                        $processedNow++;

                        continue;
                    }
                    if ($domain === 'sub_categories') {
                        $decoded['_arkan_table'] = 'wh_ItemSubGroups';
                    } elseif ($domain === 'categories') {
                        $decoded['_arkan_table'] = 'wh_ItemGroups';
                    }

                    try {
                        $counts = $this->materializer->apply($materializerDomain, [$decoded], $storeId, $catalogId, $unitId);
                        foreach (['created', 'linked', 'skipped', 'conflicts'] as $k) {
                            $results[$domain][$k] += (int) ($counts[$k]);
                        }
                        if (($counts['conflicts']) > 0) {
                            $this->recordItem($run['id'], $domain, (int) $row->source_id, 'failed', 'conflict', 'Identity or baseline conflict');
                            $results[$domain]['failed']++;
                        } else {
                            $itemStatus = ($counts['created']) > 0 ? 'imported' : (($counts['linked']) > 0 ? 'linked' : 'skipped');
                            $this->recordItem($run['id'], $domain, (int) $row->source_id, $itemStatus);
                        }
                    } catch (Throwable $e) {
                        $this->recordItem($run['id'], $domain, (int) $row->source_id, 'failed', class_basename($e), $e->getMessage());
                        $results[$domain]['failed']++;
                    }
                    $processedNow++;
                }

                if ($rows->count() < $batchLimit) {
                    $cursors[$domain.'_done'] = true;
                } else {
                    $allDone = false;
                }
            }

            $processedTotal = (int) $run['processed_records'] + $processedNow;
            $failedTotal = DB::table('arkan_import_wizard_items')
                ->where('wizard_run_id', $run['id'])
                ->where('status', 'failed')
                ->count();
            $total = max($processedTotal, (int) $run['total_records'], 1);

            if ($allDone) {
                $steps['import'] = 'completed';
                $steps['reconciliation'] = 'in_progress';
                DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
                    'status' => 'ready',
                    'current_step' => 'reconciliation',
                    'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
                    'cursor_state' => json_encode($cursors, JSON_THROW_ON_ERROR),
                    'result_summary' => json_encode($results, JSON_THROW_ON_ERROR),
                    'processed_records' => $processedTotal,
                    'failed_records' => $failedTotal,
                    'progress_percent' => 88.88,
                    'updated_at' => now(),
                ]);
            } else {
                $pct = min(85.0, 66.66 + (20.0 * $processedTotal / $total));
                DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
                    'status' => 'paused',
                    'current_step' => 'import',
                    'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
                    'cursor_state' => json_encode($cursors, JSON_THROW_ON_ERROR),
                    'result_summary' => json_encode($results, JSON_THROW_ON_ERROR),
                    'processed_records' => $processedTotal,
                    'failed_records' => $failedTotal,
                    'progress_percent' => round($pct, 2),
                    'updated_at' => now(),
                ]);
            }

            return $this->getRun($run['id']);
        } finally {
            $lock->release();
        }
    }

    private function stepReconciliation(array $run, array $steps): array
    {
        $report = $this->reconciler->buildReport($run['environment']);
        $steps['reconciliation'] = 'completed';
        $steps['finish'] = 'in_progress';

        $summary = $run['result_summary'];
        $summary['reconciliation'] = [
            'mapped_customers' => $report['nativeComparison']['summary']['mapped_customers'] ?? 0,
            'matched_customers' => $report['nativeComparison']['summary']['matched_customers'] ?? 0,
            'discrepancy_customers' => $report['nativeComparison']['summary']['discrepancy_customers'] ?? 0,
            'credit_limit_mismatches' => $report['nativeComparison']['summary']['credit_limit_mismatches'] ?? 0,
        ];

        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'current_step' => 'finish',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'result_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            'progress_percent' => 95.00,
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function stepFinish(array $run, array $steps): array
    {
        $steps['finish'] = 'completed';
        DB::table('arkan_import_wizard_runs')->where('id', $run['id'])->update([
            'status' => 'completed',
            'current_step' => 'finish',
            'step_states' => json_encode($steps, JSON_THROW_ON_ERROR),
            'progress_percent' => 100.00,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->getRun($run['id']);
    }

    private function recordItem(string $runId, string $domain, int $sourceId, string $status, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        DB::table('arkan_import_wizard_items')->upsert([
            [
                'wizard_run_id' => $runId,
                'domain' => $domain,
                'source_id' => $sourceId,
                'status' => $status,
                'error_code' => $errorCode === null ? null : mb_substr($errorCode, 0, 100),
                'error_message' => $errorMessage === null ? null : mb_substr($errorMessage, 0, 220),
                'attempts' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ], ['wizard_run_id', 'domain', 'source_id'], ['status', 'error_code', 'error_message', 'updated_at']);
    }

    private function hydrateRun(object $row): array
    {
        $failedItems = Schema::hasTable('arkan_import_wizard_items')
            ? DB::table('arkan_import_wizard_items')
                ->where('wizard_run_id', $row->id)
                ->where('status', 'failed')
                ->orderByDesc('id')
                ->limit(25)
                ->get(['domain', 'source_id', 'error_code', 'error_message', 'attempts'])
                ->map(static fn (object $item): array => (array) $item)
                ->all()
            : [];

        return [
            'id' => (string) $row->id,
            'environment' => (string) $row->environment,
            'store_id' => $row->store_id === null ? null : (int) $row->store_id,
            'catalog_id' => $row->catalog_id === null ? null : (int) $row->catalog_id,
            'unit_id' => $row->unit_id === null ? null : (int) $row->unit_id,
            'status' => (string) $row->status,
            'current_step' => (string) $row->current_step,
            'step_states' => json_decode((string) ($row->step_states ?? '{}'), true) ?: [],
            'preview_summary' => json_decode((string) ($row->preview_summary ?? '{}'), true) ?: [],
            'mapping_config' => json_decode((string) ($row->mapping_config ?? '{}'), true) ?: [],
            'cursor_state' => json_decode((string) ($row->cursor_state ?? '{}'), true) ?: [],
            'result_summary' => json_decode((string) ($row->result_summary ?? '{}'), true) ?: [],
            'backup_ref' => $row->backup_ref,
            'progress_percent' => (float) $row->progress_percent,
            'processed_records' => (int) $row->processed_records,
            'total_records' => (int) $row->total_records,
            'failed_records' => (int) $row->failed_records,
            'failed_items' => $failedItems,
            'last_error' => $row->last_error,
            'started_at' => $row->started_at,
            'paused_at' => $row->paused_at,
            'finished_at' => $row->finished_at,
        ];
    }
}
