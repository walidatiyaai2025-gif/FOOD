<?php

namespace App\Services\Arkan;

use App\Models\B2bCustomer;
use App\Services\B2bAccountLedgerService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Portable SQL/PHP reconciliation comparing staged Arkan source documents
 * against live native FOODEX accounts, invoices, returns, receipts, and Type-50 orders.
 */
final class ArkanReconciliationService
{
    public function __construct(
        private readonly B2bAccountLedgerService $ledger,
    ) {}

    private function dec(mixed $value): string
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            return '0.000';
        }

        return number_format((float) $value, 3, '.', '');
    }

    private function bcAdd3(string $a, string $b): string
    {
        return function_exists('bcadd') ? bcadd($a, $b, 3) : number_format((float) $a + (float) $b, 3, '.', '');
    }

    private function bcSub3(string $a, string $b): string
    {
        return function_exists('bcsub') ? bcsub($a, $b, 3) : number_format((float) $a - (float) $b, 3, '.', '');
    }

    private function isNonZero(string $a): bool
    {
        return function_exists('bccomp') ? bccomp(ltrim($a, '-'), '0.000', 3) > 0 : abs((float) $a) > 0.0005;
    }

    private function sourceCurrency(mixed $currencyId): ?string
    {
        return match ((int) $currencyId) {
            0, 1 => 'EGP',
            2 => 'USD',
            default => null,
        };
    }

    /** @return array<string,mixed> */
    public function buildReport(string $environment = 'production'): array
    {
        return Cache::remember("arkan.reconciliation_report.{$environment}", 300, function () use ($environment): array {
            $report = $this->computeReport($environment);
            if (Schema::hasTable('arkan_convergence_state')) {
                app(ArkanConvergence::class)->save("reconciliation.snapshot.{$environment}", $report);
            }

            return $report;
        });
    }

    /** @return array<string,mixed>|null */
    public function cachedReport(string $environment = 'production'): ?array
    {
        $cached = Cache::get("arkan.reconciliation_report.{$environment}");
        if (is_array($cached)) {
            return $cached;
        }

        if (Schema::hasTable('arkan_convergence_state')) {
            $raw = DB::table('arkan_convergence_state')
                ->where('scope', "reconciliation.snapshot.{$environment}")
                ->value('state');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && $decoded !== []) {
                Cache::put("arkan.reconciliation_report.{$environment}", $decoded, 300);

                return $decoded;
            }
        }

        return null;
    }

    public function enqueueAsync(string $environment, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'queued_at' => now('UTC')->toIso8601String(),
            'completed_at' => null,
            'error' => null,
        ];
        Cache::put("arkan.reconcile_job.{$jobId}", $payload, now()->addHours(2));
        $queue = Cache::get('arkan.reconcile_queue', []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put('arkan.reconcile_queue', array_slice($queue, -10), now()->addHours(2));

        return $jobId;
    }

    /** @return array<string,mixed>|null */
    public function asyncStatus(string $jobId): ?array
    {
        $raw = Cache::get("arkan.reconcile_job.{$jobId}");

        return is_array($raw) ? $raw : null;
    }

    /** @return array<string,mixed>|null */
    public function processNextQueued(): ?array
    {
        $queue = Cache::get('arkan.reconcile_queue', []);
        if (! is_array($queue) || $queue === []) {
            return null;
        }
        $jobId = array_shift($queue);
        Cache::put('arkan.reconcile_queue', $queue, now()->addHours(2));
        if (! is_string($jobId) || $jobId === '') {
            return null;
        }
        $job = Cache::get("arkan.reconcile_job.{$jobId}");
        if (! is_array($job)) {
            return null;
        }

        $job['status'] = 'running';
        Cache::put("arkan.reconcile_job.{$jobId}", $job, now()->addHours(2));
        try {
            $env = (string) ($job['environment'] ?? 'production');
            $this->invalidateCache($env);
            $this->buildReport($env);
            $job['status'] = 'completed';
            $job['completed_at'] = now('UTC')->toIso8601String();
        } catch (\Throwable $e) {
            $job['status'] = 'failed';
            $job['error'] = mb_substr($e->getMessage(), 0, 220);
        }
        Cache::put("arkan.reconcile_job.{$jobId}", $job, now()->addHours(2));

        return $job;
    }

    public function invalidateCache(string $environment = 'production'): void
    {
        Cache::forget("arkan.reconciliation_report.{$environment}");
        Cache::forget("arkan:diagnostics:snapshot:{$environment}");
        if (Schema::hasTable('arkan_convergence_state')) {
            $raw = DB::table('arkan_convergence_state')
                ->where('scope', "reconciliation.snapshot.{$environment}")
                ->value('state');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && $decoded !== []) {
                $decoded['stale'] = true;
                $decoded['invalidated_at'] = now('UTC')->toIso8601String();
                app(ArkanConvergence::class)->save("reconciliation.snapshot.{$environment}", $decoded);
            }
        }
    }

    /**
     * Deterministic indexed keyset traversal over `arkan_preview_rows` (avoids OFFSET scans).
     *
     * @param  callable(Collection<int,\stdClass>):void  $callback
     */
    private function keysetPreviewChunk(string $environment, string $sourceTable, callable $callback, int $batchSize = 500): void
    {
        $lastSourceId = 0;
        do {
            $rows = DB::table('arkan_preview_rows')
                ->where('environment', $environment)
                ->where('source_table', $sourceTable)
                ->where('source_id', '>', $lastSourceId)
                ->orderBy('source_id')
                ->limit($batchSize)
                ->get();
            if ($rows->isEmpty()) {
                break;
            }
            $callback($rows);
            $lastSourceId = (int) $rows->last()->source_id;
        } while ($rows->count() === $batchSize);
    }

    /** @return array<string,mixed> */
    private function computeReport(string $environment): array
    {
        $base = DB::table('arkan_preview_rows')->where('environment', $environment);

        $headerGroupMap = [];
        $paymentGroupMap = [];
        $customerSources = [];
        $headerSamples = [];
        $paymentSamples = [];
        $type50Stats = ['staged_active' => 0, 'staged_inactive' => 0, 'net_total' => 0.0];

        $this->keysetPreviewChunk($environment, 'wh_TransHeader', function ($rows) use (
            &$headerGroupMap,
            &$customerSources,
            &$headerSamples,
            &$type50Stats,
        ): void {
            foreach ($rows as $row) {
                $data = json_decode((string) $row->payload, true);
                if (! is_array($data)) {
                    continue;
                }

                $transType = (int) ($data['TransType'] ?? 0);
                $status = (int) ($data['Status'] ?? 0);
                $customerId = (int) ($data['CustomerId'] ?? 0);
                $total = (float) ($data['Total'] ?? 0);
                $netTotal = (float) ($data['NetTotal'] ?? 0);
                $paid = (float) ($data['Paid'] ?? 0);
                $balance = (float) ($data['Balance'] ?? 0);

                $groupKey = implode('|', [
                    $transType,
                    $data['CurrencyId'] ?? '',
                    $data['BranchID'] ?? '',
                    $data['PayType'] ?? '',
                    $status,
                    $data['GlPosted'] ?? '',
                ]);
                if (! isset($headerGroupMap[$groupKey])) {
                    $headerGroupMap[$groupKey] = (object) [
                        'TransType' => $data['TransType'] ?? null,
                        'CurrencyId' => $data['CurrencyId'] ?? null,
                        'BranchID' => $data['BranchID'] ?? null,
                        'PayType' => $data['PayType'] ?? null,
                        'Status' => $data['Status'] ?? null,
                        'GlPosted' => $data['GlPosted'] ?? null,
                        'records' => 0,
                        'Total' => 0.0,
                        'NetTotal' => 0.0,
                        'Paid' => 0.0,
                        'Balance' => 0.0,
                    ];
                }
                $grp = $headerGroupMap[$groupKey];
                $grp->records++;
                $grp->Total = round($grp->Total + $total, 6);
                $grp->NetTotal = round($grp->NetTotal + $netTotal, 6);
                $grp->Paid = round($grp->Paid + $paid, 6);
                $grp->Balance = round($grp->Balance + $balance, 6);

                if ($transType === 50) {
                    if ($status === 1) {
                        $type50Stats['staged_active']++;
                        $type50Stats['net_total'] = round($type50Stats['net_total'] + $netTotal, 3);
                    } else {
                        $type50Stats['staged_inactive']++;
                    }
                }

                $currency = $this->sourceCurrency($data['CurrencyId'] ?? 1);
                if ($customerId > 0 && $status === 1 && $currency !== null) {
                    $customerSources[$customerId] ??= [
                        'invoices_net' => '0.000',
                        'invoices_paid' => '0.000',
                        'returns_credit' => '0.000',
                        'receipts_credit' => '0.000',
                        'refunds_debit' => '0.000',
                        'type50_orders' => 0,
                        'by_currency' => [],
                    ];
                    $customerSources[$customerId]['by_currency'][$currency] ??= [
                        'invoices_net' => '0.000',
                        'invoices_paid' => '0.000',
                        'returns_credit' => '0.000',
                        'receipts_credit' => '0.000',
                        'refunds_debit' => '0.000',
                        'type50_orders' => 0,
                    ];
                    $bucket = &$customerSources[$customerId]['by_currency'][$currency];
                    if (in_array($transType, [3, 19], true)) {
                        $bucket['invoices_net'] = $this->bcAdd3($bucket['invoices_net'], $this->dec($netTotal));
                        $bucket['invoices_paid'] = $this->bcAdd3($bucket['invoices_paid'], $this->dec($paid));
                    } elseif (in_array($transType, [4, 20], true)) {
                        $amt = abs($netTotal) > 0.0005 ? abs($netTotal) : abs($total);
                        $bucket['returns_credit'] = $this->bcAdd3($bucket['returns_credit'], $this->dec($amt));
                    } elseif ($transType === 50) {
                        $bucket['type50_orders']++;
                    }
                    unset($bucket);
                }

                if (in_array($transType, [3, 4, 19, 20, 31, 39, 50], true)) {
                    $headerSamples[$transType] ??= [];
                    if (count($headerSamples[$transType]) < 3) {
                        $headerSamples[$transType][] = array_intersect_key(
                            $data,
                            array_flip([
                                'TransType', 'CurrencyId', 'BranchID', 'PayType', 'Status', 'GlPosted',
                                'Total', 'NetTotal', 'Paid', 'Balance',
                                'HeaderId', 'ID', 'Code', 'ReceiptNo', 'TransDate',
                                'CustomerId', 'StoreId', 'SalesRepId', 'InvHeaderID',
                            ]),
                        );
                    }
                }
            }
        });

        $this->keysetPreviewChunk($environment, 'wh_PrTrans', function ($rows) use (
            &$paymentGroupMap,
            &$customerSources,
            &$paymentSamples,
        ): void {
            foreach ($rows as $row) {
                $data = json_decode((string) $row->payload, true);
                if (! is_array($data)) {
                    continue;
                }

                $prType = (int) ($data['PrTransType'] ?? 0);
                $status = (int) ($data['Status'] ?? 0);
                $customerId = (int) ($data['CustomerId'] ?? 0);
                $val = (float) ($data['TransVal'] ?? 0);
                $invHeader = (int) ($data['InvHeaderID'] ?? 0);

                $groupKey = implode('|', [
                    $prType,
                    $data['CurrencyId'] ?? '',
                    $data['BranchID'] ?? '',
                    $status,
                    $data['GlPosted'] ?? '',
                ]);
                if (! isset($paymentGroupMap[$groupKey])) {
                    $paymentGroupMap[$groupKey] = (object) [
                        'PrTransType' => $data['PrTransType'] ?? null,
                        'CurrencyId' => $data['CurrencyId'] ?? null,
                        'BranchID' => $data['BranchID'] ?? null,
                        'Status' => $data['Status'] ?? null,
                        'GlPosted' => $data['GlPosted'] ?? null,
                        'records' => 0,
                        'TransVal' => 0.0,
                    ];
                }
                $grp = $paymentGroupMap[$groupKey];
                $grp->records++;
                $grp->TransVal = round($grp->TransVal + $val, 6);

                $currency = $this->sourceCurrency($data['CurrencyId'] ?? 1);
                if ($customerId > 0 && $status === 1 && $val > 0.0005 && $currency !== null) {
                    $customerSources[$customerId] ??= [
                        'invoices_net' => '0.000',
                        'invoices_paid' => '0.000',
                        'returns_credit' => '0.000',
                        'receipts_credit' => '0.000',
                        'refunds_debit' => '0.000',
                        'type50_orders' => 0,
                        'by_currency' => [],
                    ];
                    $customerSources[$customerId]['by_currency'][$currency] ??= [
                        'invoices_net' => '0.000',
                        'invoices_paid' => '0.000',
                        'returns_credit' => '0.000',
                        'receipts_credit' => '0.000',
                        'refunds_debit' => '0.000',
                        'type50_orders' => 0,
                    ];
                    $bucket = &$customerSources[$customerId]['by_currency'][$currency];
                    if (in_array($prType, [1, 6], true) && $invHeader === 0) {
                        $bucket['receipts_credit'] = $this->bcAdd3($bucket['receipts_credit'], $this->dec($val));
                    } elseif ($prType === 2) {
                        $bucket['refunds_debit'] = $this->bcAdd3($bucket['refunds_debit'], $this->dec($val));
                    }
                    unset($bucket);
                }

                if (in_array($prType, [1, 2, 3, 4, 6, 7], true)) {
                    $paymentSamples[$prType] ??= [];
                    if (count($paymentSamples[$prType]) < 3) {
                        $paymentSamples[$prType][] = array_intersect_key(
                            $data,
                            array_flip([
                                'PrTransType', 'CurrencyId', 'BranchID', 'Status', 'GlPosted',
                                'TransVal', 'ID', 'ReceiptNo', 'TransDate',
                                'CustomerId', 'StoreId', 'SalesRepId', 'InvHeaderID',
                            ]),
                        );
                    }
                }
            }
        });

        $groups = [
            'wh_TransHeader' => collect(array_values($headerGroupMap)),
            'wh_PrTrans' => collect(array_values($paymentGroupMap)),
        ];
        $samples = [
            'wh_TransHeader' => collect($headerSamples)->flatten(1)->values()->all(),
            'wh_PrTrans' => collect($paymentSamples)->flatten(1)->values()->all(),
        ];

        $counts = Cache::get('arkan.preview.counts.'.$environment, []);
        $staged = (clone $base)
            ->selectRaw('source_table, COUNT(*) AS n')
            ->groupBy('source_table')
            ->pluck('n', 'source_table')
            ->all();
        $staged['wh_ItemStockOnHand'] = DB::table('arkan_stock_preview')->where('environment', $environment)->count();
        if (Schema::hasTable('arkan_current_stock_preview')) {
            $staged['wh_vw_ItemStock2Now'] = DB::table('arkan_current_stock_preview')->where('environment', $environment)->count();
        }

        $stock = DB::table('arkan_stock_preview')
            ->where('environment', $environment)
            ->orderBy('id')
            ->limit(10)
            ->pluck('payload')
            ->map(static fn ($p) => json_decode((string) $p, true));

        $names = [];
        foreach (['wh_Customers', 'wh_Items', 'wh_SalesReps', 'wh_Stores', 'wh_TransTypes', 'wh_PrTransTypes', 'wh_PriceTypes'] as $t) {
            $names[$t] = [];
            foreach ((clone $base)->where('source_table', $t)->pluck('payload', 'source_id') as $id => $raw) {
                $a = json_decode((string) $raw, true);
                if (! is_array($a)) {
                    continue;
                }
                $names[$t][$id] = $a['Name_Ar'] ?? $a['Name_AR'] ?? $a['Caption_Ar'] ?? $a['PrTypeName'] ?? $a['Name_En'] ?? $a['Name'] ?? null;
            }
        }

        $headerIds = array_values(array_filter(array_map(
            static fn ($item) => $item['HeaderId'] ?? null,
            $samples['wh_TransHeader'],
        )));
        $invoiceLines = [];
        if ($headerIds !== []) {
            $this->keysetPreviewChunk($environment, 'wh_TransDetails', function ($rows) use ($headerIds, &$invoiceLines): void {
                foreach ($rows as $row) {
                    $decoded = json_decode((string) $row->payload, true);
                    if (! is_array($decoded)) {
                        continue;
                    }
                    $hid = $decoded['HeaderId'] ?? null;
                    if ($hid !== null && in_array($hid, $headerIds, true) && count($invoiceLines[$hid] ?? []) < 30) {
                        $invoiceLines[$hid][] = $decoded;
                    }
                }
            });
        }

        $products = (clone $base)->where('source_table', 'wh_Items')->orderBy('source_id')->limit(15)->pluck('payload')->map(fn ($p) => json_decode((string) $p, true));
        $customerExamples = (clone $base)->where('source_table', 'wh_Customers')->orderBy('source_id')->limit(10)->pluck('payload')->map(fn ($p) => json_decode((string) $p, true));

        $nativeComparison = $this->compareCustomers($environment, $customerSources);
        $stockComparison = $this->compareStock($environment);
        $priceComparison = $this->comparePrices($environment);
        $accountingSummary = [
            'gl_currencys' => (int) ($staged['gl_Currencys'] ?? 0),
            'gl_temp_headers' => (int) ($staged['gl_TempEntryHeader'] ?? 0),
            'gl_temp_details' => (int) ($staged['gl_TempEntryDetails'] ?? 0),
            'gl_entry_headers' => (int) ($staged['gl_EntryHeader'] ?? 0),
            'gl_entry_details' => (int) ($staged['gl_EntryDetails'] ?? 0),
            'pr_trans_details' => (int) ($staged['wh_PrTransDtls'] ?? 0),
            'type50_staged_active' => $type50Stats['staged_active'],
            'type50_staged_inactive' => $type50Stats['staged_inactive'],
            'type50_net_total' => $type50Stats['net_total'],
            'type50_materialized' => Schema::hasTable('orders')
                ? DB::table('orders')->where('order_number', 'like', 'FDX-ORDER-50-%')->count()
                : 0,
            'operational_pending' => Schema::hasTable('arkan_operational_jobs')
                ? DB::table('arkan_operational_jobs')->where('status', 'pending')->count()
                : 0,
            'operational_review' => Schema::hasTable('arkan_operational_jobs')
                ? DB::table('arkan_operational_jobs')->where('status', 'review')->count()
                : 0,
            'operational_error' => Schema::hasTable('arkan_operational_jobs')
                ? DB::table('arkan_operational_jobs')->where('status', 'error')->count()
                : 0,
        ];

        return [
            'environment' => $environment,
            'groups' => $groups,
            'samples' => $samples,
            'counts' => $counts,
            'staged' => $staged,
            'stock' => $stock,
            'generated' => now()->toIso8601String(),
            'names' => $names,
            'invoiceLines' => $invoiceLines,
            'products' => $products,
            'customerExamples' => $customerExamples,
            'nativeComparison' => $nativeComparison,
            'stockComparison' => $stockComparison,
            'priceComparison' => $priceComparison,
            'accountingSummary' => $accountingSummary,
        ];
    }

    /**
     * Compare Arkan `wh_vw_ItemStock2Now` observations against FOODEX native warehouse inventories.
     *
     * @return array{rows:list<array<string,mixed>>,summary:array<string,int>}
     */
    private function compareStock(string $environment): array
    {
        if (! Schema::hasTable('arkan_current_stock_preview')) {
            return ['rows' => [], 'summary' => ['checked' => 0, 'matched' => 0, 'differences' => 0, 'unmapped' => 0]];
        }

        $productLinks = DB::table('arkan_import_links')
            ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('scope_key', 'global')
            ->pluck('target_id', 'source_key')
            ->all();

        $warehouseLinks = [];
        foreach (['wh_Stores', 'wh_Cars'] as $table) {
            foreach (DB::table('arkan_import_links')
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', $table)
                ->where('target_table', 'warehouses')
                ->where('scope_key', 'global')
                ->get(['source_key', 'target_id']) as $l) {
                $warehouseLinks[($table === 'wh_Cars' ? '1:' : '0:').$l->source_key] = (int) $l->target_id;
            }
        }

        $previewRows = collect();
        DB::table('arkan_current_stock_preview')
            ->where('environment', $environment)
            ->orderBy('source_item_id')
            ->orderBy('source_location_id')
            ->orderBy('is_car')
            ->chunk(500, static function ($chunk) use ($previewRows): void {
                foreach ($chunk as $row) {
                    $previewRows->push($row);
                }
            });

        $prodIds = [];
        $whIds = [];
        foreach ($previewRows as $r) {
            $pid = $productLinks[(string) $r->source_item_id] ?? null;
            $wid = $warehouseLinks[($r->is_car ? '1:' : '0:').$r->source_location_id] ?? null;
            if ($pid !== null) {
                $prodIds[] = (int) $pid;
            }
            if ($wid !== null) {
                $whIds[] = (int) $wid;
            }
        }

        $nativeInventories = [];
        if ($prodIds !== [] && $whIds !== [] && Schema::hasTable('inventories')) {
            foreach (DB::table('inventories')
                ->whereIn('product_id', array_values(array_unique($prodIds)))
                ->whereIn('warehouse_id', array_values(array_unique($whIds)))
                ->get(['product_id', 'warehouse_id', 'quantity', 'reserved_quantity']) as $inv) {
                $nativeInventories[$inv->product_id.':'.$inv->warehouse_id] = $inv;
            }
        }

        $rows = [];
        $matched = 0;
        $differences = 0;
        $unmapped = 0;
        $zeroEquivalent = 0;
        foreach ($previewRows as $r) {
            $pid = $productLinks[(string) $r->source_item_id] ?? null;
            $wid = $warehouseLinks[($r->is_car ? '1:' : '0:').$r->source_location_id] ?? null;
            $srcQty = $this->dec($r->quantity);
            if ($pid === null || $wid === null) {
                if (! $this->isNonZero($srcQty)) {
                    $zeroEquivalent++;
                    $rows[] = [
                        'source_item_id' => (int) $r->source_item_id,
                        'source_location_id' => (int) $r->source_location_id,
                        'is_car' => (bool) $r->is_car,
                        'source_qty' => (float) $srcQty,
                        'native_qty' => 0.0,
                        'diff' => 0.0,
                        'status' => 'zero_equivalent',
                    ];

                    continue;
                }

                $unmapped++;
                $rows[] = [
                    'source_item_id' => (int) $r->source_item_id,
                    'source_location_id' => (int) $r->source_location_id,
                    'is_car' => (bool) $r->is_car,
                    'source_qty' => (float) $srcQty,
                    'native_qty' => null,
                    'diff' => null,
                    'status' => 'unmapped',
                ];

                continue;
            }
            $inv = $nativeInventories[$pid.':'.$wid] ?? null;
            $nativeQty = $inv !== null ? $this->dec($inv->quantity) : '0.000';
            $diff = $this->bcSub3($nativeQty, $srcQty);
            $isDiff = $this->isNonZero($diff);
            $isDiff ? $differences++ : $matched++;
            $rows[] = [
                'source_item_id' => (int) $r->source_item_id,
                'source_location_id' => (int) $r->source_location_id,
                'is_car' => (bool) $r->is_car,
                'product_id' => (int) $pid,
                'warehouse_id' => (int) $wid,
                'source_qty' => (float) $srcQty,
                'native_qty' => (float) $nativeQty,
                'diff' => (float) $diff,
                'status' => $isDiff ? 'difference' : 'matched',
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'checked' => count($rows),
                'matched' => $matched,
                'differences' => $differences,
                'unmapped' => $unmapped,
                'zero_equivalent' => $zeroEquivalent,
            ],
        ];
    }

    /** @return array{rows:list<array<string,mixed>>,summary:array<string,int>} */
    private function comparePrices(string $environment): array
    {
        if (! Schema::hasTable('arkan_price_observations')) {
            return ['rows' => [], 'summary' => ['checked' => 0, 'matched' => 0, 'differences' => 0]];
        }

        $seen = [];
        $rows = [];
        $matched = 0;
        $differences = 0;
        $unpricedEquivalent = 0;

        DB::table('arkan_price_observations as o')
            ->join('products as p', 'p.id', '=', 'o.product_id')
            ->leftJoin('catalogs as cat', 'cat.id', '=', 'p.catalog_id')
            ->leftJoin('store_products as sp', function ($join): void {
                $join->on('sp.product_id', '=', 'o.product_id')
                    ->where(function ($q): void {
                        $q->whereNull('cat.store_id')
                            ->orWhereColumn('sp.store_id', 'cat.store_id');
                    });
            })
            ->leftJoin('stores as st', 'st.id', '=', 'sp.store_id')
            ->leftJoin('store_types as stt', 'stt.id', '=', 'st.store_type_id')
            ->where(function ($q): void {
                $q->whereNull('cat.id')
                    ->orWhere(function ($b2b): void {
                        $b2b->whereRaw('LOWER(cat.channel) = ?', ['b2b'])
                            ->where('cat.is_migration_quarantine', false);
                    });
            })
            ->where(function ($q): void {
                $q->whereNull('sp.id')
                    ->orWhere('stt.code', 'B2B');
            })
            ->where('o.package_number', 1)
            ->where('o.tier_number', 5)
            ->orderByDesc('o.id')
            ->select(['o.id', 'o.product_id', 'o.source_item_key', 'o.source_price', 'p.name', 'p.sku', 'sp.price as native_price'])
            ->chunk(500, function ($obs) use (&$seen, &$rows, &$matched, &$differences, &$unpricedEquivalent): void {
                foreach ($obs as $o) {
                    if (isset($seen[$o->product_id])) {
                        continue;
                    }
                    $seen[$o->product_id] = true;
                    $src = $this->dec($o->source_price);
                    $nat = $o->native_price !== null ? $this->dec($o->native_price) : null;
                    if (! $this->isNonZero($src) && $nat === null) {
                        $unpricedEquivalent++;
                        $matched++;
                        $rows[] = [
                            'product_id' => (int) $o->product_id,
                            'sku' => (string) $o->sku,
                            'name' => (string) $o->name,
                            'source_item_id' => (int) $o->source_item_key,
                            'source_price' => 0.0,
                            'native_price' => null,
                            'diff' => 0.0,
                            'status' => 'unpriced_equivalent',
                        ];

                        continue;
                    }
                    $diff = $nat !== null ? $this->bcSub3($nat, $src) : null;
                    $isDiff = $diff === null || $this->isNonZero($diff);
                    $isDiff ? $differences++ : $matched++;
                    $rows[] = [
                        'product_id' => (int) $o->product_id,
                        'sku' => (string) $o->sku,
                        'name' => (string) $o->name,
                        'source_item_id' => (int) $o->source_item_key,
                        'source_price' => (float) $src,
                        'native_price' => $nat !== null ? (float) $nat : null,
                        'diff' => $diff !== null ? (float) $diff : null,
                        'status' => $isDiff ? 'difference' : 'matched',
                    ];
                }
            });

        return [
            'rows' => $rows,
            'summary' => [
                'checked' => count($rows),
                'matched' => $matched,
                'differences' => $differences,
                'unpriced_equivalent' => $unpricedEquivalent,
            ],
        ];
    }

    /**
     * @param  array<int,array<string,mixed>>  $customerSources
     * @return array{rows:list<array<string,mixed>>,summary:array<string,int>}
     */
    private function compareCustomers(string $environment, array $customerSources): array
    {
        $sourceCustomerPayloads = [];
        foreach (DB::table('arkan_preview_rows')
            ->where('environment', $environment)
            ->where('source_table', 'wh_Customers')
            ->get(['source_id', 'payload']) as $row) {
            $decoded = json_decode((string) $row->payload, true);
            if (is_array($decoded)) {
                $sourceCustomerPayloads[(int) $row->source_id] = $decoded;
            }
        }

        $mapped = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
            if (! Schema::hasTable($mappingTable)) {
                continue;
            }
            $query = DB::table($mappingTable)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', 'wh_Customers')
                ->where('target_table', 'b2b_customers');
            if ($mappingTable === 'arkan_import_links') {
                $query->where('scope_key', 'global');
            }
            foreach ($query->get(['source_key', 'target_id']) as $link) {
                if (ctype_digit((string) $link->source_key)) {
                    $mapped[(int) $link->source_key] = (int) $link->target_id;
                }
            }
        }

        $rows = [];
        $matched = 0;
        $discrepancies = 0;
        $creditMismatches = 0;

        // Batch check for potential opening-balance double counting across mapped customers.
        $doubleCountCustomerIds = [];
        if ($mapped !== [] && Schema::hasTable('customer_account_ledger_entries')) {
            $b2bIds = array_values($mapped);
            foreach (DB::table('customer_account_ledger_entries')
                ->whereIn('b2b_customer_id', $b2bIds)
                ->whereIn('entry_type', ['opening_balance', 'legacy_opening_balance'])
                ->whereIn('b2b_customer_id', static function ($sub): void {
                    $sub->select('b2b_customer_id')
                        ->from('customer_account_ledger_entries')
                        ->whereIn('source', ['legacy_foodex_import', 'legacy_foodex_finance']);
                })
                ->distinct()
                ->pluck('b2b_customer_id') as $dcId) {
                $doubleCountCustomerIds[(int) $dcId] = true;
            }
        }

        foreach ($mapped as $sourceId => $b2bCustomerId) {
            $b2bCustomer = B2bCustomer::query()->find($b2bCustomerId);
            $account = DB::table('b2b_accounts')->where('b2b_customer_id', $b2bCustomerId)->first();
            if (! $b2bCustomer instanceof B2bCustomer || $account === null) {
                continue;
            }

            $srcPayload = $sourceCustomerPayloads[$sourceId] ?? [];
            $src = $customerSources[$sourceId] ?? ['by_currency' => []];
            $srcBuckets = is_array($src['by_currency'] ?? null) ? $src['by_currency'] : [];
            /** @var array<string,array<string,mixed>> $srcBuckets */
            /** @var array<string,string> $sourceBalances */
            $sourceBalances = [];
            foreach ($srcBuckets as $currency => $bucket) {
                $srcCredits = $this->bcAdd3($this->bcAdd3($this->dec($bucket['returns_credit'] ?? 0), $this->dec($bucket['invoices_paid'] ?? 0)), $this->dec($bucket['receipts_credit'] ?? 0));
                $srcDebits = $this->bcAdd3($this->dec($bucket['invoices_net'] ?? 0), $this->dec($bucket['refunds_debit'] ?? 0));
                $sourceBalances[$currency] = $this->bcSub3($srcCredits, $srcDebits);
            }

            $srcCreditLimitStr = is_numeric($srcPayload['CreditLimit'] ?? null)
                ? $this->dec($srcPayload['CreditLimit'])
                : null;
            $srcCreditLimit = $srcCreditLimitStr !== null ? (float) $srcCreditLimitStr : null;

            $nativeSummary = null;
            $nativeError = null;
            try {
                $nativeSummary = $this->ledger->summary($b2bCustomer, allowInactiveAccount: true);
            } catch (\Throwable $e) {
                $nativeError = class_basename($e);
            }

            /** @var array<string,array{balance:float}> $nativeByCurrency */
            $nativeByCurrency = is_array($nativeSummary['balances_by_currency'] ?? null)
                ? $nativeSummary['balances_by_currency']
                : [];
            $currencyBalances = [];
            $isBalanceMismatch = $nativeError !== null;
            foreach (array_unique(array_merge(array_keys($sourceBalances), array_keys($nativeByCurrency))) as $currency) {
                $sourceBalanceStr = $sourceBalances[$currency] ?? '0.000';
                $nativeBalanceStrForCurrency = isset($nativeByCurrency[$currency]['balance'])
                    ? $this->dec($nativeByCurrency[$currency]['balance'])
                    : '0.000';
                $diffStr = $this->bcSub3($nativeBalanceStrForCurrency, $sourceBalanceStr);
                $currencyBalances[$currency] = [
                    'source_balance' => (float) $sourceBalanceStr,
                    'native_balance' => (float) $nativeBalanceStrForCurrency,
                    'difference' => (float) $diffStr,
                ];
                if ($this->isNonZero($diffStr)) {
                    $isBalanceMismatch = true;
                }
            }
            $primaryCurrency = array_key_exists('EGP', $currencyBalances) ? 'EGP' : (string) (array_key_first($currencyBalances) ?? 'EGP');
            $srcBalance = (float) ($sourceBalances[$primaryCurrency] ?? '0.000');
            $nativeBalance = isset($currencyBalances[$primaryCurrency]) ? (float) $currencyBalances[$primaryCurrency]['native_balance'] : 0.0;
            $balanceDiff = isset($currencyBalances[$primaryCurrency]) ? (float) ($currencyBalances[$primaryCurrency]['difference']) : 0.0;
            $nativeBalanceStr = $this->dec($nativeBalance);
            $balanceDiffStr = $this->dec($balanceDiff);
            $nativeCreditLimit = (float) $this->dec($account->credit_limit);
            $creditDiffStr = $srcCreditLimitStr !== null ? $this->bcSub3($this->dec($account->credit_limit), $srcCreditLimitStr) : '0.000';
            $creditDiff = (float) $creditDiffStr;

            $isCreditMismatch = $srcCreditLimitStr !== null && $this->isNonZero($creditDiffStr);
            $hasDoubleCountRisk = isset($doubleCountCustomerIds[$b2bCustomerId]);
            $reasons = [];
            if ($isBalanceMismatch) {
                $reasons[] = $nativeError !== null ? 'native_ledger_error' : 'balance_variance';
            }
            if ($isCreditMismatch) {
                $reasons[] = 'credit_limit_diff';
            }
            if ($hasDoubleCountRisk) {
                $reasons[] = 'potential_opening_balance_double_count';
            }
            if ($isCreditMismatch) {
                $creditMismatches++;
            }
            if ($isBalanceMismatch || $isCreditMismatch || $hasDoubleCountRisk) {
                $discrepancies++;
            } else {
                $matched++;
            }

            $rows[] = [
                'source_customer_id' => $sourceId,
                'b2b_customer_id' => $b2bCustomerId,
                'name' => (string) $b2bCustomer->name,
                'source_credit_limit' => $srcCreditLimit,
                'native_credit_limit' => $nativeCreditLimit,
                'credit_limit_diff' => $creditDiff,
                'source_balance' => $srcBalance,
                'native_balance' => $nativeBalance,
                'balance_diff' => $balanceDiff,
                'currency_balances' => $currencyBalances,
                'type50_orders' => (int) ($src['type50_orders'] ?? 0),
                'reasons' => $reasons,
                'native_error' => $nativeError,
                'status' => ($isBalanceMismatch || $isCreditMismatch || $hasDoubleCountRisk) ? 'discrepancy' : 'matched',
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'mapped_customers' => count($mapped),
                'matched_customers' => $matched,
                'discrepancy_customers' => $discrepancies,
                'credit_limit_mismatches' => $creditMismatches,
            ],
        ];
    }
}
