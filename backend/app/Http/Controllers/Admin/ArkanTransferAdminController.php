<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OrderInventoryReservationService;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read/review surfaces for FOODEX -> Arkan transfer. There is deliberately NO
 * Arkan writer here: automatic transfer stays disabled until approved. The
 * only writes are (a) recording a manually verified Arkan document against an
 * outbox row and (b) recording a manually verified customer linkage in the
 * existing arkan_import_links mapping table. Both are SUPER_ADMIN-only (same
 * authorization as Arkan diagnostics) and audited.
 *
 * Every query is schema-defensive (hasTable/hasColumn) so a partial schema
 * renders an empty list instead of a 500.
 */
final class ArkanTransferAdminController extends Controller
{
    private const SOURCE_SYSTEM = 'foodex_sqlserver';

    private const PER_PAGE = 25;

    private const EXPORT_LIMIT = 5000;

    public function __construct(
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
        private readonly OrderInventoryReservationService $reservations,
    ) {}

    // ---------------------------------------------------------------- orders

    public function orders(Request $request): View|Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $search = trim((string) $request->query('q', ''));
        $bucket = (string) $request->query('status', 'all');
        $kpis = ['pending' => 0, 'ready' => 0, 'blocked' => 0, 'transferred' => 0, 'failed' => 0];
        $schemaMissing = ! Schema::hasTable('arkan_order_outbox') || ! Schema::hasTable('orders');

        if ($schemaMissing) {
            $rows = $this->emptyPaginator($request);
        } else {
            foreach (DB::table('arkan_order_outbox')->selectRaw('status, COUNT(*) as c')->groupBy('status')->get() as $r) {
                $kpis[$this->orderBucket((string) $r->status)] += (int) $r->c;
            }
            $query = $this->orderQuery($search, $bucket);
            if ($request->query('export') === 'csv') {
                return $this->csv('arkan-order-transfer.csv',
                    ['outbox_id', 'order_number', 'customer', 'date', 'warehouse', 'driver', 'van', 'quantity', 'total', 'currency', 'payment_status', 'status', 'blocking_reason', 'arkan_document_reference', 'attempts', 'created_at', 'updated_at'],
                    $query->limit(self::EXPORT_LIMIT)->get()->map(fn ($r): array => $this->orderCsvRow($this->presentOrder($r))));
            }
            $rows = $query->paginate(self::PER_PAGE)->withQueryString();
            $rows->setCollection($rows->getCollection()->map(fn ($r): array => $this->presentOrder($r)));
        }

        return view('admin.arkan-order-transfer', $this->pageData($user, 'orders') + [
            'rows' => $rows, 'kpis' => $kpis, 'search' => $search, 'bucket' => $bucket,
            'schemaMissing' => $schemaMissing,
        ]);
    }

    /** Record a manually verified Arkan document; idempotent. */
    public function recordVerifiedDocument(Request $request, int $outbox): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'document_reference' => ['required', 'string', 'max:120'],
            'confirm' => ['accepted'],
        ]);
        abort_unless(Schema::hasTable('arkan_order_outbox'), 404);
        $reference = trim($input['document_reference']);
        $already = false;

        DB::transaction(function () use ($outbox, $reference, $user, &$already): void {
            $row = DB::table('arkan_order_outbox')->where('id', $outbox)->lockForUpdate()->first();
            abort_if($row === null, 404);
            if ($this->orderBucket((string) $row->status) === 'transferred') {
                $already = true; // idempotent: never overwrite the first verified reference

                return;
            }

            $order = Schema::hasTable('orders') ? Order::query()->find((int) $row->order_id) : null;
            if ($order !== null && $this->shouldFinalize($order)) {
                // finalizeArkanPosted() itself is not idempotent (it re-reads
                // sale_pending_arkan movements), so it is called at most once:
                // guarded by the outbox status above and shouldFinalize().
                $this->reservations->finalizeArkanPosted($order, $user);
            }

            $update = ['status' => 'transferred', 'reason' => 'verified_document_recorded', 'updated_at' => now()];
            if (Schema::hasColumn('arkan_order_outbox', 'arkan_document_reference')) {
                $update['arkan_document_reference'] = $reference;
            } else {
                $update['reason'] = 'verified_doc:'.mb_substr($reference, 0, 100);
            }
            if (Schema::hasColumn('arkan_order_outbox', 'attempts')) {
                $update['attempts'] = (int) ($row->attempts ?? 0) + 1;
            }
            if (Schema::hasColumn('arkan_order_outbox', 'last_attempt_at')) {
                $update['last_attempt_at'] = now();
            }
            if (Schema::hasColumn('arkan_order_outbox', 'transferred_at')) {
                $update['transferred_at'] = now();
            }
            if (Schema::hasColumn('arkan_order_outbox', 'transferred_by')) {
                $update['transferred_by'] = $user->getKey();
            }
            DB::table('arkan_order_outbox')->where('id', $outbox)->update($update);
        });

        if (! $already) {
            $this->audit->record('arkan.transfer.order_document_recorded', $user, null, null, [
                'outbox_id' => $outbox, 'arkan_document_reference' => $reference,
            ], $request);
        }

        return redirect()->route('admin.arkan-transfer.orders')
            ->with('arkan_status', __($already
                ? 'arkan_transfer.document_already_recorded'
                : 'arkan_transfer.document_recorded'));
    }

    // ------------------------------------------------------------- customers

    public function customers(Request $request): View|Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $search = trim((string) $request->query('q', ''));
        $linkage = (string) $request->query('linkage', 'unlinked');
        if (! in_array($linkage, ['all', 'linked', 'unlinked'], true)) {
            $linkage = 'unlinked';
        }
        $schemaMissing = ! Schema::hasTable('b2b_customers');
        $kpis = ['unlinked' => 0, 'linked' => 0];

        if ($schemaMissing) {
            $rows = $this->emptyPaginator($request);
        } else {
            $linkedIds = $this->linkedB2bCustomerIds();
            $total = DB::table('b2b_customers')->count();
            $kpis = ['linked' => count($linkedIds), 'unlinked' => max(0, $total - count($linkedIds))];
            $duplicatePhones = $this->duplicatePhoneSet();
            $query = $this->customerQuery($search, $linkage, $linkedIds);
            if ($request->query('export') === 'csv') {
                return $this->csv('arkan-customer-transfer.csv',
                    ['id', 'name', 'phone', 'email', 'address', 'created_at', 'approval', 'arkan_id', 'eligibility', 'blocking_reasons', 'duplicate_phone'],
                    $query->limit(self::EXPORT_LIMIT)->get()
                        ->map(fn ($r): array => $this->customerCsvRow($this->presentCustomer($r, $duplicatePhones))));
            }
            $rows = $query->paginate(self::PER_PAGE)->withQueryString();
            $rows->setCollection($rows->getCollection()
                ->map(fn ($r): array => $this->presentCustomer($r, $duplicatePhones)));
        }

        return view('admin.arkan-customer-transfer', $this->pageData($user, 'customers') + [
            'rows' => $rows, 'kpis' => $kpis, 'search' => $search, 'linkage' => $linkage,
            'schemaMissing' => $schemaMissing,
        ]);
    }

    /** Record a manually verified linkage in the existing mapping table; idempotent. */
    public function linkCustomer(Request $request, int $customer): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'arkan_customer_id' => ['required', 'string', 'max:190'],
            'confirm' => ['accepted'],
        ]);
        abort_unless(Schema::hasTable('b2b_customers') && Schema::hasTable('arkan_import_links'), 404);
        abort_unless(DB::table('b2b_customers')->where('id', $customer)->exists(), 404);
        $sourceKey = trim($input['arkan_customer_id']);

        $existingForCustomer = DB::table('arkan_import_links')
            ->where('source_system', self::SOURCE_SYSTEM)->where('source_table', 'wh_Customers')
            ->where('target_table', 'b2b_customers')->where('target_id', $customer)
            ->value('source_key');
        if ($existingForCustomer !== null) {
            return redirect()->route('admin.arkan-transfer.customers')
                ->with('arkan_status', __('arkan_transfer.customer_already_linked'));
        }
        $conflict = DB::table('arkan_import_links')
            ->where('source_system', self::SOURCE_SYSTEM)->where('source_table', 'wh_Customers')
            ->where('source_key', $sourceKey)->where('target_table', 'b2b_customers')
            ->where('target_id', '!=', $customer)->exists();
        if ($conflict) {
            return redirect()->route('admin.arkan-transfer.customers')
                ->withErrors(['arkan_customer_id' => __('arkan_transfer.linkage_conflict')]);
        }

        DB::table('arkan_import_links')->insertOrIgnore([
            'source_system' => self::SOURCE_SYSTEM,
            'source_table' => 'wh_Customers',
            'source_key' => $sourceKey,
            'target_table' => 'b2b_customers',
            'target_id' => $customer,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->record('arkan.transfer.customer_linked', $user, null, null, [
            'b2b_customer_id' => $customer, 'arkan_customer_id' => $sourceKey,
        ], $request);

        return redirect()->route('admin.arkan-transfer.customers', ['linkage' => 'all'])
            ->with('arkan_status', __('arkan_transfer.customer_linked'));
    }

    // -------------------------------------------------------- duplicate phones

    public function duplicatePhones(Request $request): View|Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $search = trim((string) $request->query('q', ''));
        $groups = $this->duplicatePhoneGroups($search);
        $kpis = [
            'groups' => $groups->count(),
            'records' => $groups->sum(fn (array $g): int => count($g['records'])),
        ];

        if ($request->query('export') === 'csv') {
            return $this->csv('duplicate-phones.csv',
                ['normalized_phone', 'source', 'id', 'name', 'phone', 'arkan_id', 'status'],
                $groups->take(self::EXPORT_LIMIT)->flatMap(fn (array $g): array => array_map(
                    fn (array $r): array => [$g['phone'], $r['source'], $r['id'], $r['name'], $r['phone'], $r['arkan_id'], $r['status']],
                    $g['records'],
                )));
        }

        return view('admin.duplicate-phones', $this->pageData($user, 'duplicate-phones') + [
            'rows' => $this->paginateCollection($groups, $request),
            'kpis' => $kpis, 'search' => $search, 'schemaMissing' => false,
        ]);
    }

    // ------------------------------------------------------- driver assignments

    public function driverAssignments(Request $request): View|Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $search = trim((string) $request->query('q', ''));
        $schemaMissing = ! Schema::hasTable('arkan_rep_assignment_events')
            || ! Schema::hasTable('arkan_sales_representatives')
            || ! Schema::hasTable('b2b_customers');
        $rows = collect();
        $counts = collect();

        if (! $schemaMissing) {
            $latest = DB::table('arkan_rep_assignment_events')
                ->selectRaw('MAX(id) as id')->groupBy('b2b_customer_id');
            $query = DB::table('arkan_rep_assignment_events as events')
                ->joinSub($latest, 'latest', 'latest.id', '=', 'events.id')
                ->join('b2b_customers as customers', 'customers.id', '=', 'events.b2b_customer_id')
                ->leftJoin('arkan_sales_representatives as reps', 'reps.id', '=', 'events.representative_id')
                ->whereNotNull('events.representative_id')
                ->orderBy('reps.name')->orderBy('customers.name')
                ->select([
                    'reps.id as representative_id', 'reps.name as representative_name',
                    'reps.code as representative_code', 'reps.source_key as representative_arkan_id',
                    'customers.id as customer_id', 'customers.name as customer_name',
                    'customers.phone as customer_phone', 'events.source_customer_key',
                    'events.sequence', 'events.observed_at',
                ]);
            if (Schema::hasColumn('arkan_sales_representatives', 'is_active_at_import')) {
                $query->addSelect('reps.is_active_at_import');
            }
            if ($search !== '') {
                $query->where(fn (Builder $q) => $q
                    ->where('reps.name', 'like', "%{$search}%")
                    ->orWhere('customers.name', 'like', "%{$search}%")
                    ->orWhere('customers.phone', 'like', "%{$search}%"));
            }
            $rows = $query->get()->map(fn ($r): array => [
                'representative_id' => $r->representative_id,
                'representative_name' => $r->representative_name,
                'representative_code' => $r->representative_code,
                'representative_arkan_id' => $r->representative_arkan_id,
                'representative_active' => isset($r->is_active_at_import) ? (bool) $r->is_active_at_import : null,
                'customer_id' => $r->customer_id,
                'customer_name' => $r->customer_name,
                'customer_phone' => $r->customer_phone,
                'arkan_customer_id' => $r->source_customer_key,
                'sequence' => $r->sequence,
                'observed_at' => $r->observed_at,
            ]);
            $counts = $rows->groupBy('representative_id')->map(fn (Collection $g): array => [
                'name' => $g->first()['representative_name'],
                'code' => $g->first()['representative_code'],
                'count' => $g->count(),
            ])->sortByDesc('count')->values();
        }

        if ($request->query('export') === 'csv') {
            return $this->csv('driver-assignments.csv',
                ['representative', 'code', 'representative_arkan_id', 'customer', 'customer_phone', 'arkan_customer_id', 'sequence', 'observed_at'],
                $rows->take(self::EXPORT_LIMIT)->map(fn (array $r): array => [
                    $r['representative_name'], $r['representative_code'], $r['representative_arkan_id'],
                    $r['customer_name'], $r['customer_phone'], $r['arkan_customer_id'],
                    $r['sequence'], $r['observed_at'],
                ]));
        }

        return view('admin.driver-assignments', $this->pageData($user, 'driver-assignments') + [
            'rows' => $this->paginateCollection($rows, $request),
            'counts' => $counts,
            'kpis' => ['drivers' => $counts->count(), 'assigned' => $rows->count()],
            'search' => $search, 'schemaMissing' => $schemaMissing,
        ]);
    }

    // ---------------------------------------------------------------- queries

    private function orderQuery(string $search, string $bucket): Builder
    {
        $has = fn (string $t, string $c): bool => Schema::hasTable($t) && Schema::hasColumn($t, $c);
        $q = DB::table('arkan_order_outbox as outbox')
            ->leftJoin('orders', 'orders.id', '=', 'outbox.order_id')
            ->orderByDesc('outbox.id')
            ->select([
                'outbox.id as outbox_id', 'outbox.order_id', 'outbox.status', 'outbox.reason',
                'outbox.created_at as outbox_created_at', 'outbox.updated_at as outbox_updated_at',
            ]);
        foreach (['arkan_document_reference', 'attempts', 'last_attempt_at', 'transferred_at'] as $c) {
            $q->addSelect($has('arkan_order_outbox', $c) ? "outbox.{$c}" : DB::raw("NULL as {$c}"));
        }
        foreach (['order_number', 'channel', 'status as order_status', 'currency', 'grand_total', 'created_at as order_created_at'] as $expr) {
            $col = trim(explode(' as ', $expr)[0]);
            $alias = trim(explode(' as ', $expr)[1] ?? $col);
            $q->addSelect($has('orders', $col) ? "orders.{$expr}" : DB::raw("NULL as {$alias}"));
        }

        // Customer name: B2B first, then legacy customer.
        $nameParts = [];
        if ($has('orders', 'b2b_customer_id') && Schema::hasTable('b2b_customers')) {
            $q->leftJoin('b2b_customers', 'b2b_customers.id', '=', 'orders.b2b_customer_id');
            $nameParts[] = 'b2b_customers.name';
            $q->addSelect('orders.b2b_customer_id');
            if (Schema::hasTable('arkan_import_links')) {
                $q->addSelect(DB::raw('(SELECT MIN(source_key) FROM arkan_import_links WHERE target_table = \'b2b_customers\' AND target_id = orders.b2b_customer_id) as arkan_customer_id'));
            } else {
                $q->addSelect(DB::raw('NULL as arkan_customer_id'));
            }
        } else {
            $q->addSelect(DB::raw('NULL as b2b_customer_id'), DB::raw('NULL as arkan_customer_id'));
        }
        if ($has('orders', 'customer_id') && Schema::hasTable('customers')) {
            $q->leftJoin('customers', 'customers.id', '=', 'orders.customer_id');
            $nameParts[] = 'customers.name';
        }
        $q->addSelect($nameParts === []
            ? DB::raw('NULL as customer_name')
            : DB::raw('COALESCE('.implode(', ', $nameParts).') as customer_name'));

        if ($has('orders', 'warehouse_id') && Schema::hasTable('warehouses')) {
            $q->leftJoin('warehouses', 'warehouses.id', '=', 'orders.warehouse_id')
                ->addSelect('warehouses.name as warehouse_name');
        } else {
            $q->addSelect(DB::raw('NULL as warehouse_name'));
        }

        $q->addSelect(Schema::hasTable('order_items') && $has('order_items', 'quantity')
            ? DB::raw('(SELECT COALESCE(SUM(quantity), 0) FROM order_items WHERE order_items.order_id = orders.id) as total_quantity')
            : DB::raw('NULL as total_quantity'));

        // Latest driver assignment / van assignment / invoice per order.
        if (Schema::hasTable('driver_assignments') && Schema::hasTable('drivers') && Schema::hasTable('users')) {
            $q->addSelect(DB::raw('(SELECT users.name FROM driver_assignments JOIN drivers ON drivers.id = driver_assignments.driver_id JOIN users ON users.id = drivers.user_id WHERE driver_assignments.order_id = orders.id ORDER BY driver_assignments.id DESC LIMIT 1) as driver_name'));
        } else {
            $q->addSelect(DB::raw('NULL as driver_name'));
        }
        if (Schema::hasTable('order_van_assignments') && Schema::hasTable('vans')) {
            $q->addSelect(DB::raw('(SELECT vans.code FROM order_van_assignments JOIN vans ON vans.id = order_van_assignments.van_id WHERE order_van_assignments.order_id = orders.id ORDER BY order_van_assignments.id DESC LIMIT 1) as van_code'));
        } else {
            $q->addSelect(DB::raw('NULL as van_code'));
        }
        if (Schema::hasTable('invoices') && $has('invoices', 'order_id')) {
            $col = $has('invoices', 'payment_status_snapshot') ? 'payment_status_snapshot' : 'status';
            $q->addSelect(DB::raw("(SELECT {$col} FROM invoices WHERE invoices.order_id = orders.id ORDER BY invoices.id DESC LIMIT 1) as payment_status"));
        } elseif ($has('orders', 'payment_method')) {
            $q->addSelect('orders.payment_method as payment_status');
        } else {
            $q->addSelect(DB::raw('NULL as payment_status'));
        }

        if ($bucket !== 'all') {
            $statuses = array_keys(array_filter($this->bucketMap(), fn (string $b): bool => $b === $bucket));
            $bucket === 'pending'
                ? $q->where(fn (Builder $w) => $w->whereIn('outbox.status', $statuses)
                    ->orWhereNotIn('outbox.status', array_keys($this->bucketMap())))
                : $q->whereIn('outbox.status', $statuses);
        }
        if ($search !== '') {
            $q->where(function (Builder $w) use ($search, $has): void {
                $w->where('outbox.id', 'like', "%{$search}%");
                if ($has('orders', 'order_number')) {
                    $w->orWhere('orders.order_number', 'like', "%{$search}%");
                }
                if (Schema::hasTable('b2b_customers')) {
                    $w->orWhere('b2b_customers.name', 'like', "%{$search}%");
                }
                if ($has('arkan_order_outbox', 'arkan_document_reference')) {
                    $w->orWhere('outbox.arkan_document_reference', 'like', "%{$search}%");
                }
            });
        }

        return $q;
    }

    /** @param list<int> $linkedIds */
    private function customerQuery(string $search, string $linkage, array $linkedIds): Builder
    {
        $has = fn (string $c): bool => Schema::hasColumn('b2b_customers', $c);
        $q = DB::table('b2b_customers as c')->orderByDesc('c.id')
            ->select(['c.id', 'c.created_at']);
        foreach (['name', 'phone', 'email', 'legacy_customer_id'] as $c) {
            $q->addSelect($has($c) ? "c.{$c}" : DB::raw("NULL as {$c}"));
        }
        if (Schema::hasTable('arkan_import_links')) {
            $q->addSelect(DB::raw('(SELECT MIN(source_key) FROM arkan_import_links WHERE target_table = \'b2b_customers\' AND target_id = c.id) as arkan_id'));
        } else {
            $q->addSelect(DB::raw('NULL as arkan_id'));
        }
        if (Schema::hasTable('b2b_accounts') && Schema::hasColumn('b2b_accounts', 'b2b_customer_id')) {
            $q->leftJoin('b2b_accounts as accounts', 'accounts.b2b_customer_id', '=', 'c.id')
                ->addSelect('accounts.status as approval_status');
        } else {
            $q->addSelect(DB::raw('NULL as approval_status'));
        }
        if ($has('address')) {
            $q->addSelect('c.address')->addSelect(DB::raw('NULL as address_city'));
        } elseif (Schema::hasTable('addresses') && $has('legacy_customer_id')) {
            $q->addSelect(DB::raw('(SELECT line1 FROM addresses WHERE addresses.customer_id = c.legacy_customer_id ORDER BY addresses.id DESC LIMIT 1) as address'))
                ->addSelect(DB::raw('(SELECT city FROM addresses WHERE addresses.customer_id = c.legacy_customer_id ORDER BY addresses.id DESC LIMIT 1) as address_city'));
        } else {
            $q->addSelect(DB::raw('NULL as address'))->addSelect(DB::raw('NULL as address_city'));
        }

        if ($linkage === 'linked') {
            $q->whereIn('c.id', $linkedIds === [] ? [0] : $linkedIds);
        } elseif ($linkage === 'unlinked' && $linkedIds !== []) {
            $q->whereNotIn('c.id', $linkedIds);
        }
        if ($search !== '') {
            $q->where(fn (Builder $w) => $w
                ->where('c.name', 'like', "%{$search}%")
                ->orWhere('c.phone', 'like', "%{$search}%")
                ->orWhere('c.email', 'like', "%{$search}%"));
        }

        return $q;
    }

    // -------------------------------------------------------------- presenters

    /** @return array<string, string> status => KPI bucket */
    private function bucketMap(): array
    {
        return [
            'pending' => 'pending', 'queued' => 'pending', 'new' => 'pending',
            'ready' => 'ready', 'eligible' => 'ready',
            'blocked' => 'blocked',
            'transferred' => 'transferred', 'posted' => 'transferred', 'completed' => 'transferred',
            'failed' => 'failed', 'error' => 'failed',
        ];
    }

    private function orderBucket(string $status): string
    {
        return $this->bucketMap()[strtolower(trim($status))] ?? 'pending';
    }

    private function presentOrder(object $r): array
    {
        $bucket = $this->orderBucket((string) $r->status);
        $reasons = [];
        if ($bucket !== 'transferred') {
            if (empty($r->arkan_customer_id)) {
                $reasons[] = 'customer_not_linked';
            }
            $reasons[] = 'writer_not_approved';
        }
        $reference = $r->arkan_document_reference
            ?? (str_starts_with((string) $r->reason, 'verified_doc:')
                ? substr((string) $r->reason, strlen('verified_doc:')) : null);

        return [
            'outbox_id' => $r->outbox_id, 'order_id' => $r->order_id,
            'order_number' => $r->order_number ?? ('#'.$r->order_id),
            'customer_name' => $r->customer_name, 'arkan_customer_id' => $r->arkan_customer_id,
            'date' => $r->order_created_at ?? $r->outbox_created_at,
            'warehouse' => $r->warehouse_name, 'driver' => $r->driver_name, 'van' => $r->van_code,
            'quantity' => $r->total_quantity, 'total' => $r->grand_total, 'currency' => $r->currency,
            'payment_status' => $r->payment_status, 'order_status' => $r->order_status,
            'status' => $r->status, 'bucket' => $bucket, 'reasons' => $reasons,
            'document_reference' => $reference, 'attempts' => (int) ($r->attempts ?? 0),
            'created_at' => $r->outbox_created_at, 'updated_at' => $r->outbox_updated_at,
            'transferred_at' => $r->transferred_at ?? null,
        ];
    }

    private function orderCsvRow(array $r): array
    {
        return [$r['outbox_id'], $r['order_number'], $r['customer_name'], $r['date'], $r['warehouse'],
            $r['driver'], $r['van'], $r['quantity'], $r['total'], $r['currency'], $r['payment_status'],
            $r['bucket'], implode(';', $r['reasons']), $r['document_reference'], $r['attempts'],
            $r['created_at'], $r['updated_at']];
    }

    /** @param array<string, true> $duplicatePhones */
    private function presentCustomer(object $r, array $duplicatePhones): array
    {
        $normalized = $this->normalizePhone((string) ($r->phone ?? ''));
        $isDuplicate = $normalized !== '' && isset($duplicatePhones[$normalized]);
        $reasons = [];
        if (empty($r->name)) {
            $reasons[] = 'missing_name';
        }
        if (empty($r->phone)) {
            $reasons[] = 'missing_phone';
        }
        if ($isDuplicate) {
            $reasons[] = 'duplicate_phone';
        }
        if ($r->approval_status !== null && ! in_array(strtolower((string) $r->approval_status), ['active', 'approved'], true)) {
            $reasons[] = 'not_approved';
        }
        if (empty($r->arkan_id)) {
            $reasons[] = 'writer_not_approved';
        }

        return [
            'id' => $r->id, 'name' => $r->name, 'phone' => $r->phone, 'email' => $r->email,
            'address' => trim(implode(', ', array_filter([$r->address ?? null, $r->address_city ?? null]))) ?: null, 'created_at' => $r->created_at,
            'approval_status' => $r->approval_status, 'arkan_id' => $r->arkan_id,
            'linked' => ! empty($r->arkan_id), 'duplicate_phone' => $isDuplicate,
            'reasons' => $reasons,
            'bucket' => ! empty($r->arkan_id) ? 'linked' : ($reasons === ['writer_not_approved'] ? 'ready' : 'blocked'),
        ];
    }

    private function customerCsvRow(array $r): array
    {
        return [$r['id'], $r['name'], $r['phone'], $r['email'], $r['address'], $r['created_at'],
            $r['approval_status'], $r['arkan_id'], $r['bucket'], implode(';', $r['reasons']),
            $r['duplicate_phone'] ? 'yes' : 'no'];
    }

    // --------------------------------------------------------- duplicate phones

    /** @return Collection<int, array{phone: string, records: list<array<string, mixed>>}> */
    private function duplicatePhoneGroups(string $search): Collection
    {
        $sources = [
            // table => [phone column, status expression column or null]
            'b2b_customers' => ['phone', null],
            'customers' => ['phone', null],
            'platform_customers' => ['phone', 'is_active'],
            'b2c_customers' => ['phone', null],
            'users' => ['phone_e164', 'is_active'],
        ];
        $groups = [];
        foreach ($sources as $table => [$phoneColumn, $statusColumn]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $phoneColumn)) {
                continue;
            }
            $select = ['id', $phoneColumn.' as phone'];
            $select[] = Schema::hasColumn($table, 'name') ? 'name' : DB::raw('NULL as name');
            $select[] = $statusColumn !== null && Schema::hasColumn($table, $statusColumn)
                ? $statusColumn.' as status_flag' : DB::raw('NULL as status_flag');
            foreach (DB::table($table)->whereNotNull($phoneColumn)->where($phoneColumn, '!=', '')
                ->orderBy('id')->get($select) as $row) {
                $normalized = $this->normalizePhone((string) $row->phone);
                if (strlen($normalized) < 7) {
                    continue;
                }
                $groups[$normalized][] = [
                    'source' => $table, 'id' => $row->id, 'name' => $row->name,
                    'phone' => $row->phone, 'arkan_id' => null,
                    'status' => $row->status_flag === null ? null : ((bool) $row->status_flag ? 'active' : 'inactive'),
                ];
            }
        }

        // Attach Arkan ids for B2B records in duplicate groups.
        $b2bIds = [];
        foreach ($groups as $records) {
            if (count($records) < 2) {
                continue;
            }
            foreach ($records as $record) {
                if ($record['source'] === 'b2b_customers') {
                    $b2bIds[] = (int) $record['id'];
                }
            }
        }
        $arkanIds = [];
        if ($b2bIds !== [] && Schema::hasTable('arkan_import_links')) {
            $arkanIds = DB::table('arkan_import_links')->where('target_table', 'b2b_customers')
                ->whereIn('target_id', $b2bIds)->pluck('source_key', 'target_id')->all();
        }

        return collect($groups)
            ->filter(fn (array $records): bool => count($records) > 1)
            ->map(function (array $records, string $phone) use ($arkanIds): array {
                foreach ($records as &$record) {
                    if ($record['source'] === 'b2b_customers') {
                        $record['arkan_id'] = $arkanIds[$record['id']] ?? null;
                    }
                }

                return ['phone' => $phone, 'records' => array_values($records)];
            })
            ->filter(function (array $group) use ($search): bool {
                if ($search === '') {
                    return true;
                }
                if (str_contains($group['phone'], $this->normalizePhone($search)) && $this->normalizePhone($search) !== '') {
                    return true;
                }
                foreach ($group['records'] as $record) {
                    if (str_contains(mb_strtolower((string) $record['name']), mb_strtolower($search))) {
                        return true;
                    }
                }

                return false;
            })
            ->sortByDesc(fn (array $g): int => count($g['records']))
            ->values();
    }

    /** @return array<string, true> normalized phones appearing more than once across customer sources */
    private function duplicatePhoneSet(): array
    {
        $counts = [];
        foreach (['b2b_customers', 'customers', 'platform_customers', 'b2c_customers'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'phone')) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('phone')->pluck('phone') as $phone) {
                $normalized = $this->normalizePhone((string) $phone);
                if (strlen($normalized) >= 7) {
                    $counts[$normalized] = ($counts[$normalized] ?? 0) + 1;
                }
            }
        }

        return array_fill_keys(array_keys(array_filter($counts, fn (int $c): bool => $c > 1)), true);
    }

    /** Digits only; drop international prefix and Kuwait country code so +965… == local. */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '965') && strlen($digits) > 8) {
            $digits = substr($digits, 3);
        }

        return ltrim($digits, '0') === '' ? $digits : ltrim($digits, '0');
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<int> */
    private function linkedB2bCustomerIds(): array
    {
        if (! Schema::hasTable('arkan_import_links')) {
            return [];
        }

        return DB::table('arkan_import_links')->where('target_table', 'b2b_customers')
            ->distinct()->pluck('target_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * finalizeArkanPosted() aborts unless the order is a linked B2B order and
     * double-decrements if called twice; only call it when a pending Arkan
     * stock movement exists and no arkan_posted sale was recorded yet.
     */
    private function shouldFinalize(Order $order): bool
    {
        if (strtolower((string) $order->channel) !== 'b2b' || ! $order->b2b_customer_id
            || ! Schema::hasTable('stock_movements') || ! Schema::hasTable('arkan_import_links')) {
            return false;
        }
        $linked = DB::table('arkan_import_links')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('target_table', 'b2b_customers')
            ->where('target_id', (int) $order->b2b_customer_id)->exists();
        if (! $linked) {
            return false;
        }
        $pending = DB::table('stock_movements')
            ->where('reference_type', 'order')->where('reference_id', $order->getKey())
            ->where('type', 'sale_pending_arkan')->exists();
        $alreadyPosted = DB::table('stock_movements')
            ->where('reference_type', 'order')->where('reference_id', $order->getKey())
            ->where('type', 'sale')->where('reason', 'arkan_posted')->exists();

        return $pending && ! $alreadyPosted;
    }

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }

    /** @return array<string, mixed> */
    private function pageData(User $user, string $active): array
    {
        return [
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'activeTransferTab' => $active,
        ];
    }

    private function emptyPaginator(Request $request): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, self::PER_PAGE, 1, ['path' => $request->url()]);
    }

    private function paginateCollection(Collection $items, Request $request): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('page', 1));

        return (new LengthAwarePaginator(
            $items->forPage($page, self::PER_PAGE)->values(),
            $items->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        ));
    }

    /** @param list<string> $headers */
    private function csv(string $filename, array $headers, Collection $rows): Response
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($v) => $v === null ? '' : (string) $v, (array) $row));
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return response($content === false ? '' : $content, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
