<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanOperationalAccess;
use App\Services\Arkan\ArkanPreviewStage;
use App\Services\Arkan\ArkanSourceCatalog;
use App\Services\Arkan\ArkanStockPreview;
use App\Support\AdminNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
        $customer = $invoices = $payments = $lines = null;
        if (isset($v['customer'])) {
            $customer = (clone $base)->where('source_table', 'wh_Customers')->where('source_id', $v['customer'])->first();
            abort_unless($customer !== null, 404);
            $invoices = (clone $base)->where('source_table', 'wh_TransHeader')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.CustomerId')) = ?", [(string) $v['customer']])->orderByDesc('source_id')->paginate(25, ['*'], 'invoices_page')->withQueryString();
            $payments = (clone $base)->where('source_table', 'wh_PrTrans')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.CustomerId')) = ?", [(string) $v['customer']])->orderByDesc('source_id')->paginate(25, ['*'], 'payments_page')->withQueryString();
            if (isset($v['invoice'])) {
                abort_unless((clone $base)->where('source_table', 'wh_TransHeader')->where('source_id', $v['invoice'])->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.CustomerId')) = ?", [(string) $v['customer']])->exists(), 404);
                $lines = (clone $base)->where('source_table', 'wh_TransDetails')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.HeaderId')) = ?", [(string) $v['invoice']])->orderBy('source_id')->paginate(50, ['*'], 'lines_page')->withQueryString();
            }
        }
        $names = [];
        foreach ((clone $base)->where('source_table', 'wh_Items')->pluck('payload', 'source_id') as $id => $raw) {
            $a = json_decode($raw, true);
            $names[$id] = $a['Name_Ar'] ?? $a['Name_En'] ?? $id;
        }

        return response()->view('admin.arkan-customer-ledger', array_merge($this->navigation($r), compact('customers', 'customer', 'invoices', 'payments', 'lines', 'names')))->header('Cache-Control', 'private, no-store');
    }

    public function reconciliation(Request $r)
    {
        $this->guard($r);
        $v = $r->validate(['environment' => 'sometimes|in:local,production']);
        $environment = $v['environment'] ?? 'production';
        abort_unless(app()->environment('local') || $environment === 'production', 403);
        $base = DB::table('arkan_preview_rows')->where('environment', $environment);
        $groups = [];
        $samples = [];
        foreach (['wh_TransHeader' => ['TransType', 'CurrencyId', 'BranchID', 'PayType', 'Status', 'GlPosted'], 'wh_PrTrans' => ['PrTransType', 'CurrencyId', 'BranchID', 'Status', 'GlPosted']] as $table => $keys) {
            $query = (clone $base)->where('source_table', $table);
            $fields = $table === 'wh_TransHeader' ? ['Total', 'NetTotal', 'Paid', 'Balance'] : ['TransVal'];
            $parts = [];
            foreach ($keys as $k) {
                $parts[] = "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.".$k."'))";
            }
            $agg = [];
            foreach ($fields as $f) {
                $agg[] = "SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.".$f."')) AS DECIMAL(30,6))) AS ".$f;
            }
            $groups[$table] = (clone $query)->selectRaw(implode(', ', array_map(fn ($p, $k) => $p.' AS '.$k, $parts, $keys)).', COUNT(*) AS records, '.implode(', ', $agg))->groupByRaw(implode(', ', $parts))->get();
            $samples[$table] = [];
            $types = $table === 'wh_TransHeader' ? [3, 4, 19, 20, 31, 39] : [1, 2, 3, 4, 6, 7];
            $typeKey = $table === 'wh_TransHeader' ? 'TransType' : 'PrTransType';
            foreach ($types as $type) {
                foreach ((clone $query)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.".$typeKey."')) = ?", [(string) $type])->orderByDesc('source_id')->limit(3)->get() as $row) {
                    $data = json_decode($row->payload, true);
                    $samples[$table][] = array_intersect_key($data, array_flip(array_merge($keys, $fields, ['HeaderId', 'ID', 'Code', 'ReceiptNo', 'TransDate', 'CustomerId', 'StoreId', 'SalesRepId', 'InvHeaderID'])));
                }
            }
        }
        $counts = Cache::get('arkan.preview.counts.'.$environment, []);
        $staged = (clone $base)->selectRaw('source_table, COUNT(*) AS n')->groupBy('source_table')->pluck('n', 'source_table')->all();
        $staged['wh_ItemStockOnHand'] = DB::table('arkan_stock_preview')->where('environment', $environment)->count();
        $stock = DB::table('arkan_stock_preview')->where('environment', $environment)->orderBy('id')->limit(10)->pluck('payload')->map(fn ($p) => json_decode($p, true));
        $names = [];
        foreach (['wh_Customers', 'wh_Items', 'wh_SalesReps', 'wh_Stores', 'wh_TransTypes', 'wh_PrTransTypes', 'wh_PriceTypes'] as $t) {
            $names[$t] = [];
            foreach ((clone $base)->where('source_table', $t)->pluck('payload', 'source_id') as $id => $raw) {
                $a = json_decode($raw, true);
                $names[$t][$id] = $a['Name_Ar'] ?? $a['Name_AR'] ?? $a['Caption_Ar'] ?? $a['PrTypeName'] ?? $a['Name_En'] ?? $a['Name'] ?? null;
            }
        }
        $invoiceLines = [];
        foreach ($samples['wh_TransHeader'] as $invoice) {
            $id = $invoice['HeaderId'] ?? null;
            if (! $id) {
                continue;
            }$invoiceLines[$id] = (clone $base)->where('source_table', 'wh_TransDetails')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.HeaderId')) = ?", [(string) $id])->limit(30)->pluck('payload')->map(fn ($p) => json_decode($p, true))->all();
        }
        $products = (clone $base)->where('source_table', 'wh_Items')->orderBy('source_id')->limit(15)->pluck('payload')->map(fn ($p) => json_decode($p, true));
        $customerExamples = (clone $base)->where('source_table', 'wh_Customers')->orderBy('source_id')->limit(10)->pluck('payload')->map(fn ($p) => json_decode($p, true));
        $generated = now()->toIso8601String();

        return response()->view('admin.arkan-reconciliation', array_merge($this->navigation($r), compact('environment', 'groups', 'samples', 'counts', 'staged', 'stock', 'generated', 'names', 'invoiceLines', 'products', 'customerExamples')))->header('Cache-Control', 'private, no-store');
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
