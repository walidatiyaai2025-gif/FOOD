<?php

namespace App\Services\Arkan;

use App\Models\B2bCustomer;
use App\Services\B2bAccountLedgerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Portable SQL/PHP reconciliation comparing staged Arkan source documents
 * against live native FOODEX accounts, invoices, returns, receipts, and Type-50 orders.
 */
final class ArkanReconciliationService
{
    public function __construct(
        private readonly B2bAccountLedgerService $ledger,
    ) {}

    /** @return array<string,mixed> */
    public function buildReport(string $environment = 'production'): array
    {
        $base = DB::table('arkan_preview_rows')->where('environment', $environment);

        $headerGroupMap = [];
        $paymentGroupMap = [];
        $customerSources = [];
        $headerSamples = [];
        $paymentSamples = [];
        $type50Stats = ['staged_active' => 0, 'staged_inactive' => 0, 'net_total' => 0.0];

        (clone $base)->where('source_table', 'wh_TransHeader')
            ->orderBy('source_id')
            ->chunk(500, function ($rows) use (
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

                    if ($customerId > 0 && $status === 1) {
                        $customerSources[$customerId] ??= [
                            'invoices_net' => 0.0,
                            'invoices_paid' => 0.0,
                            'returns_credit' => 0.0,
                            'receipts_credit' => 0.0,
                            'refunds_debit' => 0.0,
                            'type50_orders' => 0,
                        ];
                        if (in_array($transType, [3, 19], true)) {
                            $customerSources[$customerId]['invoices_net'] += $netTotal;
                            $customerSources[$customerId]['invoices_paid'] += $paid;
                        } elseif (in_array($transType, [4, 20], true)) {
                            $amt = abs($netTotal) > 0.0005 ? abs($netTotal) : abs($total);
                            $customerSources[$customerId]['returns_credit'] += $amt;
                        } elseif ($transType === 50) {
                            $customerSources[$customerId]['type50_orders']++;
                        }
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

        (clone $base)->where('source_table', 'wh_PrTrans')
            ->orderBy('source_id')
            ->chunk(500, function ($rows) use (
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

                    if ($customerId > 0 && $status === 1 && $val > 0.0005) {
                        $customerSources[$customerId] ??= [
                            'invoices_net' => 0.0,
                            'invoices_paid' => 0.0,
                            'returns_credit' => 0.0,
                            'receipts_credit' => 0.0,
                            'refunds_debit' => 0.0,
                            'type50_orders' => 0,
                        ];
                        if (in_array($prType, [1, 6], true) && $invHeader === 0) {
                            $customerSources[$customerId]['receipts_credit'] += $val;
                        } elseif ($prType === 2) {
                            $customerSources[$customerId]['refunds_debit'] += $val;
                        }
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
            (clone $base)->where('source_table', 'wh_TransDetails')
                ->orderBy('source_id')
                ->chunk(500, function ($rows) use ($headerIds, &$invoiceLines): void {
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
            'accountingSummary' => $accountingSummary,
        ];
    }

    /**
     * @param  array<int,array<string,float|int>>  $customerSources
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

        foreach ($mapped as $sourceId => $b2bCustomerId) {
            $b2bCustomer = B2bCustomer::query()->find($b2bCustomerId);
            $account = DB::table('b2b_accounts')->where('b2b_customer_id', $b2bCustomerId)->first();
            if (! $b2bCustomer instanceof B2bCustomer || $account === null) {
                continue;
            }

            $srcPayload = $sourceCustomerPayloads[$sourceId] ?? [];
            $src = $customerSources[$sourceId] ?? [
                'invoices_net' => 0.0,
                'invoices_paid' => 0.0,
                'returns_credit' => 0.0,
                'receipts_credit' => 0.0,
                'refunds_debit' => 0.0,
                'type50_orders' => 0,
            ];
            $srcCredits = $src['returns_credit'] + $src['invoices_paid'] + $src['receipts_credit'];
            $srcDebits = $src['invoices_net'] + $src['refunds_debit'];
            $srcBalance = round($srcCredits - $srcDebits, 3);
            $srcCreditLimit = is_numeric($srcPayload['CreditLimit'] ?? null)
                ? round((float) $srcPayload['CreditLimit'], 3)
                : null;

            $nativeSummary = null;
            $nativeError = null;
            try {
                $nativeSummary = $this->ledger->summary($b2bCustomer);
            } catch (\Throwable $e) {
                $nativeError = class_basename($e);
            }

            $nativeBalance = $nativeSummary !== null ? (float) $nativeSummary['balance'] : null;
            $nativeCreditLimit = round((float) $account->credit_limit, 3);
            $balanceDiff = $nativeBalance !== null ? round($nativeBalance - $srcBalance, 3) : null;
            $creditDiff = $srcCreditLimit !== null ? round($nativeCreditLimit - $srcCreditLimit, 3) : 0.0;

            $isCreditMismatch = $srcCreditLimit !== null && abs($creditDiff) > 0.01;
            $isBalanceMismatch = $balanceDiff === null || abs($balanceDiff) > 0.01;
            if ($isCreditMismatch) {
                $creditMismatches++;
            }
            if ($isBalanceMismatch || $isCreditMismatch) {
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
                'type50_orders' => (int) $src['type50_orders'],
                'native_error' => $nativeError,
                'status' => ($isBalanceMismatch || $isCreditMismatch) ? 'discrepancy' : 'matched',
            ];
        }

        return [
            'rows' => array_slice($rows, 0, 100),
            'summary' => [
                'mapped_customers' => count($mapped),
                'matched_customers' => $matched,
                'discrepancy_customers' => $discrepancies,
                'credit_limit_mismatches' => $creditMismatches,
            ],
        ];
    }
}
