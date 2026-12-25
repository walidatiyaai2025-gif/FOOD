<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\B2bCustomer;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanOperationalAccess;
use App\Services\Arkan\ArkanPreviewStage;
use App\Services\Arkan\ArkanReconciliationService;
use App\Services\Arkan\ArkanSourceCatalog;
use App\Services\Arkan\ArkanStockPreview;
use App\Services\B2bAccountLedgerService;
use App\Support\AdminNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ArkanPreviewController extends Controller
{
    private function guard(Request $r): void
    {
        $u = $r->user();
        abort_unless($u instanceof User && $u->is_active && $u->hasRole('SUPER_ADMIN'), 403);
        if (! app()->environment('local')) {
            abort_unless(app(ArkanOperationalAccess::class)->canRead(), 403);
        }
    }

    public function index(Request $r)
    {
        $this->guard($r);
        $tables = array_merge(ArkanSourceCatalog::tables(), ['wh_ItemStockOnHand']);
        $v = $r->validate(['environment' => 'sometimes|in:local,production', 'table' => 'sometimes|in:'.implode(',', $tables)]);
        $environment = $v['environment'] ?? 'production';
        abort_unless(app()->environment('local') || $environment === 'production', 403);
        $table = $v['table'] ?? 'wh_Items';
        $stock = $table === 'wh_ItemStockOnHand';
        $rows = DB::table($stock ? 'arkan_stock_preview' : 'arkan_preview_rows')->where('environment', $environment);
        if (! $stock) {
            $rows->where('source_table', $table);
        }
        $rows = $rows->orderBy('id')->paginate(25)->withQueryString();
        $counts = Cache::get('arkan.preview.counts.'.$environment, []);
        $staged = DB::table('arkan_preview_rows')->where('environment', $environment)->selectRaw('source_table, COUNT(*) as total')->groupBy('source_table')->pluck('total', 'source_table')->all();
        $staged['wh_ItemStockOnHand'] = DB::table('arkan_stock_preview')->where('environment', $environment)->count();
        $progress = [];
        $done = 0;
        foreach ($tables as $t) {
            $total = $counts[$t] ?? null;
            $n = (int) ($staged[$t] ?? 0);
            $pct = $total === null ? null : ($total === 0 ? ($n === 0 ? 100 : 0) : min(100, round(100 * $n / $total, 2)));
            $progress[$t] = ['count' => $n, 'total' => $total, 'percent' => $pct];
            if ($pct === 100.0 || $pct === 100) {
                $done++;
            }
        }
        $user = $r->user();
        app()->setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');
        $ar = app()->getLocale() === 'ar';
        $navGroups = app(AdminNavigation::class)->groupsFor($user);
        $navContext = 'administration_hub';
        $panel = $r->query('panel') === 'records' ? 'records' : 'progress';
        $overall = round(100 * $done / count($tables), 2);

        return response()->view('admin.arkan-preview', compact('tables', 'environment', 'table', 'rows', 'progress', 'overall', 'user', 'ar', 'navGroups', 'navContext', 'panel'))->header('Cache-Control', 'private, no-store');
    }

    public function customerLedger(Request $r)
    {
        $this->guard($r);
        $v = $r->validate(['customer' => 'sometimes|integer|min:1', 'invoice' => 'sometimes|integer|min:1', 'q' => 'nullable|string|max:100']);
        $base = DB::table('arkan_preview_rows')->where('environment', 'production');
        $customers = (clone $base)->where('source_table', 'wh_Customers');
        if (! empty($v['q'])) {
            $customers->where('payload', 'like', '%'.$v['q'].'%');
        }
        $customers = $customers->orderBy('source_id')->paginate(25, ['*'], 'customers_page')->withQueryString();
        $customer = $invoices = $payments = $lines = $nativeLedger = null;
        if (isset($v['customer'])) {
            $sourceCustomerId = (int) $v['customer'];
            $customer = (clone $base)->where('source_table', 'wh_Customers')->where('source_id', $sourceCustomerId)->first();
            abort_unless($customer !== null, 404);

            $driver = DB::getDriverName();
            $hasCustomerIdx = Schema::hasColumn('arkan_preview_rows', 'source_customer_id');
            $hasHeaderIdx = Schema::hasColumn('arkan_preview_rows', 'source_header_id');

            $invoicesQuery = (clone $base)->where('source_table', 'wh_TransHeader');
            $paymentsQuery = (clone $base)->where('source_table', 'wh_PrTrans');

            $applyCustomerFilter = static function ($query) use ($driver, $hasCustomerIdx, $sourceCustomerId): void {
                $query->where(function ($sub) use ($driver, $hasCustomerIdx, $sourceCustomerId): void {
                    if ($hasCustomerIdx) {
                        $sub->where('source_customer_id', $sourceCustomerId);
                    }
                    if ($driver === 'mysql') {
                        $sub->orWhereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.CustomerId')) AS UNSIGNED) = ?", [$sourceCustomerId]);
                    } elseif ($driver === 'sqlite') {
                        $sub->orWhereRaw("CAST(json_extract(payload, '$.CustomerId') AS INTEGER) = ?", [$sourceCustomerId]);
                    }
                });
            };

            $applyCustomerFilter($invoicesQuery);
            $applyCustomerFilter($paymentsQuery);

            $invoices = $invoicesQuery->orderByDesc('source_id')->paginate(25, ['*'], 'invoices_page')->withQueryString();
            $payments = $paymentsQuery->orderByDesc('source_id')->paginate(25, ['*'], 'payments_page')->withQueryString();

            if (isset($v['invoice'])) {
                $invoiceId = (int) $v['invoice'];
                $ownedInvoiceQuery = (clone $base)->where('source_table', 'wh_TransHeader')->where('source_id', $invoiceId);
                $applyCustomerFilter($ownedInvoiceQuery);
                abort_unless($ownedInvoiceQuery->exists(), 404);

                $linesQuery = (clone $base)->where('source_table', 'wh_TransDetails')
                    ->where(function ($sub) use ($driver, $hasHeaderIdx, $invoiceId): void {
                        if ($hasHeaderIdx) {
                            $sub->where('source_header_id', $invoiceId);
                        }
                        if ($driver === 'mysql') {
                            $sub->orWhereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.HeaderId')) AS UNSIGNED) = ?", [$invoiceId]);
                        } elseif ($driver === 'sqlite') {
                            $sub->orWhereRaw("CAST(json_extract(payload, '$.HeaderId') AS INTEGER) = ?", [$invoiceId]);
                        }
                    });
                $lines = $linesQuery->orderBy('source_id')->paginate(50, ['*'], 'lines_page')->withQueryString();
            }

            $nativeLedger = $this->nativeCustomerLedger($sourceCustomerId);
        }
        $names = Cache::remember('arkan.preview.item_names.production', 300, static function () use ($base): array {
            $map = [];
            (clone $base)->where('source_table', 'wh_Items')
                ->select(['source_id', 'payload'])
                ->orderBy('source_id')
                ->chunk(500, static function ($rows) use (&$map): void {
                    foreach ($rows as $row) {
                        $a = json_decode((string) $row->payload, true);
                        $map[$row->source_id] = $a['Name_Ar'] ?? $a['Name_En'] ?? $row->source_id;
                    }
                });

            return $map;
        });

        return response()->view('admin.arkan-customer-ledger', array_merge($this->navigation($r), compact('customers', 'customer', 'invoices', 'payments', 'lines', 'names', 'nativeLedger')))->header('Cache-Control', 'private, no-store');
    }

    public function reconciliation(Request $r, ArkanReconciliationService $reconciler)
    {
        $this->guard($r);
        $v = $r->validate(['environment' => 'sometimes|in:local,production']);
        $environment = $v['environment'] ?? 'production';
        abort_unless(app()->environment('local') || $environment === 'production', 403);

        $report = $reconciler->buildReport($environment);

        return response()->view('admin.arkan-reconciliation', array_merge($this->navigation($r), $report))->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed>|null */
    private function nativeCustomerLedger(int $sourceCustomerId): ?array
    {
        $b2bId = null;
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $query = DB::table($table)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', 'wh_Customers')
                ->where('source_key', (string) $sourceCustomerId)
                ->where('target_table', 'b2b_customers');
            if ($table === 'arkan_import_links') {
                $query->where('scope_key', 'global');
            }
            $b2bId = $query->value('target_id');
            if ($b2bId !== null) {
                break;
            }
        }
        if ($b2bId === null) {
            return null;
        }
        $b2b = B2bCustomer::query()->find((int) $b2bId);
        if (! $b2b instanceof B2bCustomer) {
            return null;
        }
        try {
            $summary = app(B2bAccountLedgerService::class)->summary($b2b);

            return [
                'b2b_customer_id' => (int) $b2bId,
                'credit_limit' => (float) $summary['credit_limit'],
                'balance' => (float) $summary['balance'],
                'balance_direction' => (string) $summary['balance_direction'],
                'outstanding_receivable' => (float) $summary['outstanding_receivable'],
                'available_credit_line' => (float) $summary['available_credit_line'],
                'currency' => (string) $summary['currency'],
            ];
        } catch (\Throwable) {
            return ['b2b_customer_id' => (int) $b2bId, 'error' => true];
        }
    }

    public function run(Request $r)
    {
        $this->guard($r);
        $tables = array_merge(ArkanSourceCatalog::tables(), ['wh_ItemStockOnHand']);
        $v = $r->validate(['environment' => 'required|in:local,production', 'table' => 'required|in:'.implode(',', $tables)]);
        if (! app()->environment('local')) {
            abort_unless($v['environment'] === 'production' && app(ArkanOperationalAccess::class)->canRead(), 403);
        }
        if ($r->has('save_export_setting')) {
            DB::table('arkan_convergence_settings')->updateOrInsert(['environment' => $v['environment']], ['customer_export' => $r->boolean('customer_export'), 'changed_by' => $r->user()->id, 'updated_at' => now()]);

            return back()->with('preview_status', 'Saved. Delivery remains blocked until approved writer is available.');
        }
        try {
            if ($r->boolean('refresh_counts')) {
                $c = app(ArkanIntegrationSettings::class)->connection($v['environment']);
                abort_unless(($c['mode'] ?? 'direct_sql') === 'direct_sql', 422);
                $counts = app(ArkanDirectSqlSource::class)->sourceCounts($c);
                Cache::put('arkan.preview.counts.'.$v['environment'], $counts, now()->addDay());

                return back()->with('preview_status', 'Source counts refreshed');
            }
            $result = $v['table'] === 'wh_ItemStockOnHand' ? app(ArkanStockPreview::class)->run($v['environment']) : app(ArkanPreviewStage::class)->run($v['environment'], $v['table'], 1);

            return back()->with('preview_status', json_encode($result));
        } catch (\Throwable $e) {
            return back()->with('preview_status', 'Read failed; check local configuration.');
        }
    }

    private function navigation(Request $request): array
    {
        $user = $request->user();
        app()->setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');

        return ['user' => $user, 'navGroups' => app(AdminNavigation::class)->groupsFor($user), 'navContext' => 'administration_hub'];
    }
}
