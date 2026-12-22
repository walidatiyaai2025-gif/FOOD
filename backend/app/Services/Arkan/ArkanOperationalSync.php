<?php

namespace App\Services\Arkan;

use App\Services\LegacyStockLocationResolver;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ArkanOperationalSync
{
    private const SOURCE = 'foodex_sqlserver';

    private const ENV = 'production';

    private function local(): void
    {
        app(ArkanOperationalAccess::class)->assertMaterialization();
    }

    private function json(array $v): string
    {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }

    private function require(bool $ok, string $why): void
    {
        if (! $ok) {
            throw new DomainException($why);
        }
    }

    private function row(string $table, int $id): array
    {
        $raw = DB::table('arkan_preview_rows')->where('environment', self::ENV)->where('source_table', $table)->where('source_id', $id)->value('payload');
        $this->require($raw !== null, 'source_row_missing');

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private function map(string $table, int $key, string $target): ?int
    {
        if ($key <= 0) {
            return null;
        }
        $a = DB::table('legacy_import_mappings')->where('source_system', self::SOURCE)->where('source_table', $table)->where('source_key', (string) $key)->where('target_table', $target)->value('target_id');
        $b = DB::table('arkan_import_links')->where('source_system', self::SOURCE)->where('source_table', $table)->where('source_key', (string) $key)->where('target_table', $target)->where('scope_key', 'global')->value('target_id');
        $this->require(! $a || ! $b || (int) $a === (int) $b, 'identity_mapping_conflict');

        return $a || $b ? (int) ($a ?? $b) : null;
    }

    private function bind(string $source, int $key, string $target, int $id, array $data): void
    {
        $old = $this->map($source, $key, $target);
        $this->require($old === null || $old === $id, 'identity_rebind_refused');
        if ($old !== null) {
            return;
        }
        DB::table('legacy_import_mappings')->insert(['source_system' => self::SOURCE, 'source_table' => $source, 'source_key' => (string) $key, 'target_table' => $target, 'target_id' => $id, 'source_hash' => hash('sha256', $this->json($data)), 'metadata' => $this->json(['source' => $data, '_migration' => ['phase' => 'arkan-operational-local']]), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function date(mixed $v): string
    {
        $raw = (string) $v;
        $d = \DateTimeImmutable::createFromFormat('!Ymd', $raw);
        $this->require($d !== false && $d->format('Ymd') === $raw, 'invalid_source_date');

        return $d->format('Y-m-d H:i:s');
    }

    private function money(mixed $v): float
    {
        $this->require(is_numeric($v) && is_finite((float) $v) && abs((float) $v) < 100000000000, 'invalid_amount');

        return round((float) $v, 3);
    }

    private function currency(array $r): void
    {
        $this->require(in_array((int) ($r['CurrencyId'] ?? -1), [0, 1], true), 'currency_not_confirmed');
    }

    private function customer(int $key): array
    {
        $id = $this->map('wh_Customers', $key, 'customers');
        $bid = $this->map('wh_Customers', $key, 'b2b_customers');
        $pid = $this->map('wh_Customers', $key, 'platform_customers');
        $c = $id ? DB::table('customers')->where('id', $id)->where('type', 'b2b')->first() : null;
        $this->require($c !== null && $bid !== null && $pid !== null, 'customer_identity_missing');
        $this->require(DB::table('b2b_customers')->where('id', $bid)->where('legacy_customer_id', $id)->exists() && DB::table('platform_customers')->where('id', $pid)->where('legacy_customer_id', $id)->exists(), 'customer_scope_mismatch');
        $account = DB::table('b2b_accounts')->where('customer_id', $id)->where('b2b_customer_id', $bid)->value('id');

        return [$c, $bid, $pid, $account];
    }

    private function warehouse(int $key, ?int $type = null): object
    {
        $prefer = $type !== null && in_array($type, LegacyStockLocationResolver::CAR_PREFERRED_TYPES, true);
        $id = $this->map($prefer ? 'wh_Cars' : 'wh_Stores', $key, 'warehouses');
        if (! $id) {
            $id = $this->map($prefer ? 'wh_Stores' : 'wh_Cars', $key, 'warehouses');
        }
        $w = $id ? DB::table('warehouses')->where('id', $id)->first() : null;
        $this->require($w !== null && DB::table('stores')->join('store_types', 'store_types.id', '=', 'stores.store_type_id')->where('stores.id', $w->store_id)->where('store_types.code', 'B2B')->exists(), 'warehouse_scope_missing');

        return $w;
    }

    public function enqueue(string $table, array $rows): void
    {
        $this->local();
        $jobs = [];
        foreach ($rows as $r) {
            $domain = match ($table) {
                'wh_Customers' => 'customer','wh_Items' => 'product','wh_SalesReps' => 'representative','wh_TransHeader','wh_TransDetails' => 'document','wh_PrTrans' => 'finance',default => null
            };
            if (! $domain) {
                continue;
            }
            $id = (int) ($r[match ($table) {
                'wh_TransHeader','wh_TransDetails' => 'HeaderId',default => 'ID'
            }] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($table === 'wh_TransHeader' && ! in_array((int) ($r['TransType'] ?? 0), [3, 4, 19, 20, ...self::HISTORY_TYPES], true)) {
                continue;
            }
            $jobs[$domain.':'.$id] = ['domain' => $domain, 'source_id' => $id, 'status' => 'pending', 'reason' => null, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk(array_values($jobs), 500) as $chunk) {
            DB::table('arkan_operational_jobs')->upsert($chunk, ['domain', 'source_id'], ['status', 'reason', 'updated_at']);
        }
    }

    public function seed(): array
    {
        $this->local();
        // Existing imported identities are reused, never recreated on the basis of names.
        foreach (['wh_Customers' => ['customer', 'customers'], 'wh_Items' => ['product', 'products'], 'wh_SalesReps' => ['representative', 'arkan_sales_representatives']] as $source => [$domain,$target]) {
            $rows = DB::table('arkan_preview_rows as p')->where('p.environment', self::ENV)->where('p.source_table', $source)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('legacy_import_mappings as m')->where('m.source_system', self::SOURCE)->where('m.source_table', $source)->where('m.target_table', $target)->whereRaw('m.source_key=CAST(p.source_id AS CHAR)'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('arkan_import_links as m')->where('m.source_system', self::SOURCE)->where('m.source_table', $source)->where('m.target_table', $target)->where('m.scope_key', 'global')->whereRaw('m.source_key=CAST(p.source_id AS CHAR)'))
                ->select('p.id', 'p.payload');
            $rows->chunkById(500, fn ($rs) => $this->enqueue($source, $rs->map(fn ($r) => json_decode($r->payload, true, 512, JSON_THROW_ON_ERROR))->all()), 'p.id', 'id');
        }
        $this->require(isset(app(ArkanConvergence::class)->state('operational.snapshot.wh_TransHeader')['complete_at'],app(ArkanConvergence::class)->state('operational.snapshot.wh_TransDetails')['complete_at'],app(ArkanConvergence::class)->state('operational.snapshot.wh_PrTrans')['complete_at']), 'full_source_snapshot_required');
        // Seed only missing native records and mapped headers with a changed amount/status.
        DB::statement("INSERT IGNORE INTO arkan_operational_jobs(domain,source_id,status,created_at,updated_at)
        SELECT 'document',p.source_id,'pending',NOW(),NOW() FROM arkan_preview_rows p
        LEFT JOIN legacy_import_mappings m ON m.source_system='foodex_sqlserver' AND m.source_table='wh_TransHeader' AND m.source_key=CAST(p.source_id AS CHAR) AND m.target_table=CASE WHEN JSON_EXTRACT(p.payload,'$.TransType') IN (4,20) THEN 'customer_account_ledger_entries' ELSE 'invoices' END
        WHERE p.environment='production' AND p.source_table='wh_TransHeader' AND JSON_EXTRACT(p.payload,'$.TransType') IN (3,4,19,20)
        AND ((m.id IS NULL AND JSON_EXTRACT(p.payload,'$.Status')=1) OR (m.id IS NOT NULL AND (NOT(JSON_EXTRACT(p.payload,'$.Status') <=> JSON_EXTRACT(m.metadata,'$.source.Status')) OR NOT(CAST(JSON_UNQUOTE(JSON_EXTRACT(p.payload,'$.NetTotal')) AS DECIMAL(18,3)) <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(m.metadata,'$.source.NetTotal')) AS DECIMAL(18,3))) OR NOT(CAST(JSON_UNQUOTE(JSON_EXTRACT(p.payload,'$.Paid')) AS DECIMAL(18,3)) <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(m.metadata,'$.source.Paid')) AS DECIMAL(18,3))))))");
        DB::statement("INSERT IGNORE INTO arkan_operational_jobs(domain,source_id,status,created_at,updated_at)
        SELECT 'finance',p.source_id,'pending',NOW(),NOW() FROM arkan_preview_rows p
        LEFT JOIN legacy_import_mappings m ON m.source_system='foodex_sqlserver' AND m.source_table='wh_PrTrans' AND m.source_key=CAST(p.source_id AS CHAR) AND m.target_table='legacy_finance_transactions'
        WHERE p.environment='production' AND p.source_table='wh_PrTrans' AND ((m.id IS NULL AND JSON_EXTRACT(p.payload,'$.Status')=1) OR (m.id IS NOT NULL AND (NOT(CAST(JSON_UNQUOTE(JSON_EXTRACT(p.payload,'$.TransVal')) AS DECIMAL(18,3)) <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(m.metadata,'$.source.TransVal')) AS DECIMAL(18,3))) OR NOT(JSON_EXTRACT(p.payload,'$.Status') <=> JSON_EXTRACT(m.metadata,'$.source.Status')))))");

        return $this->health();
    }

    public function run(int $limit = 100, int $partition = 0, int $partitions = 1): array
    {
        $this->local();
        if (! (app(ArkanConvergence::class)->state('operational.control')['enabled'] ?? false)) {
            return ['disabled' => true, 'remaining' => 0];
        }
        // Retry transient transport/database failures and dependencies, but never re-post an ambiguous financial record.
        DB::table('arkan_operational_jobs')->where('status', 'error')->where('attempts', '<', 3)->where('updated_at', '<=', now()->subMinutes(2))->update(['status' => 'pending', 'reason' => null, 'updated_at' => now()]);
        DB::table('arkan_operational_jobs')->where('status', 'review')->whereIn('reason', ['customer_identity_missing', 'invoice_product_unmapped', 'history_product_unmapped', 'history_supplier_unmapped', 'receipt_invoice_owner_unresolved', 'refund_return_unresolved', 'return_invoice_unresolved', 'receipt_settlement_missing', 'history_warehouse_missing'])->where('attempts', '<', 3)->where('updated_at', '<=', now()->subMinutes(5))->update(['status' => 'pending', 'reason' => null, 'updated_at' => now()]);

        $this->require($partitions >= 1 && $partitions <= 8 && $partition >= 0 && $partition < $partitions, 'invalid_worker_partition');
        $lock = Cache::lock('arkan.operational.materialize.'.($partitions > 1 ? $partition : 'single'), 3600);
        if (! $lock->get()) {
            return ['busy' => true];
        }
        $counts = [];
        try {
            $base = DB::table('arkan_operational_jobs')->where('status', 'pending');
            if ($partitions > 1) {
                $base->whereRaw('MOD(source_id, ?) = ?', [$partitions, $partition]);
            } $remaining = (clone $base)->count();
            $hasDocuments = DB::table('arkan_operational_jobs')->where('status', 'pending')->whereIn('domain', ['customer', 'product', 'representative', 'document'])->exists();
            if ($hasDocuments) {
                $base->whereIn('domain', ['customer', 'product', 'representative', 'document']);
            } $jobs = $base->orderByRaw("CASE domain WHEN 'representative' THEN 0 WHEN 'customer' THEN 1 WHEN 'product' THEN 2 WHEN 'document' THEN 3 ELSE 4 END")->orderBy('id')->limit(max(1, min(2000, $limit)))->get();
            if ($jobs->isEmpty()) {
                return ['waiting' => true, 'remaining' => $remaining];
            }
            foreach ($jobs as $job) {
                try {
                    DB::transaction(function () use ($job) {
                        $current = DB::table('arkan_operational_jobs')->where('id', $job->id)->lockForUpdate()->first();
                        if (! $current || $current->status !== 'pending') {
                            return;
                        }
                        $status = match ($job->domain) {
                            'customer','product','representative' => $this->master($job->domain, (int) $job->source_id),
                            'document' => $this->document((int) $job->source_id),
                            'finance' => $this->finance((int) $job->source_id),
                            default => throw new DomainException('unsupported_domain')
                        };
                        DB::table('arkan_operational_jobs')->where('id', $job->id)->where('updated_at', $job->updated_at)->update(['status' => $status, 'reason' => null, 'attempts' => DB::raw('attempts+1'), 'updated_at' => now()]);
                    }, 3);
                    $state = 'processed';
                } catch (DomainException $e) {
                    $state = 'review';
                    DB::table('arkan_operational_jobs')->where('id', $job->id)->where('updated_at', $job->updated_at)->update(['status' => $state, 'reason' => $e->getMessage(), 'attempts' => DB::raw('attempts+1'), 'updated_at' => now()]);
                } catch (\Throwable $e) {
                    $state = 'error';
                    DB::table('arkan_operational_jobs')->where('id', $job->id)->where('updated_at', $job->updated_at)->update(['status' => $state, 'reason' => class_basename($e), 'attempts' => DB::raw('attempts+1'), 'updated_at' => now()]);
                    report($e);
                }
                $counts[$state] = ($counts[$state] ?? 0) + 1;
            }
        } finally {
            $lock->release();
        }

        return $counts + ['remaining' => DB::table('arkan_operational_jobs')->where('status', 'pending')->when($partitions > 1, fn ($q) => $q->whereRaw('MOD(source_id, ?) = ?', [$partitions, $partition]))->count()];
    }

    public function health(): array
    {
        return DB::table('arkan_operational_jobs')->selectRaw('domain,status,reason,count(*) n')->groupBy('domain', 'status', 'reason')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function master(string $domain, int $id): string
    {
        $source = match ($domain) {
            'customer' => 'wh_Customers','product' => 'wh_Items','representative' => 'wh_SalesReps', default => throw new DomainException('unsupported_master_domain')
        };
        $r = $this->row($source, $id);
        $store = DB::table('stores')->join('store_types', 'store_types.id', '=', 'stores.store_type_id')->where('store_types.code', 'B2B')->where('stores.is_active', true)->pluck('stores.id');
        $this->require($store->count() === 1, 'ambiguous_b2b_store');
        $storeId = (int) $store->first();
        $catalog = DB::table('catalogs')->where('store_id', $storeId)->whereRaw('LOWER(channel)=?', ['b2b'])->where('is_active', true)->where('is_migration_quarantine', false)->pluck('id');
        $unit = DB::table('units')->where('code', 'FDX-BASE')->value('id');
        $this->require($catalog->count() === 1 && $unit !== null, 'missing_native_catalog_or_unit');
        $m = app(ArkanAdditiveMaterializer::class);
        $result = $m->apply(match ($domain) {
            'customer' => 'customers','product' => 'products','representative' => 'representatives', default => throw new DomainException('unsupported_master_domain')
        }, [$r], $storeId, (int) $catalog->first(), (int) $unit);
        $this->require(! $result['conflicts'], 'master_identity_conflict');
        if ($domain === 'representative') {
            $driver = app(ArkanRepresentativeDriverProjection::class)->apply($r);
            $this->require(in_array($driver, ['created_pending_contact', 'linked'], true), $driver);
        }
        if ($domain === 'customer') {
            $nameResult = app(ArkanMappedCustomerUpdates::class)->apply($r);
            $m->apply('assignments', [$r], $storeId);
            if (in_array($nameResult, ['baseline_required', 'conflict'], true)) {
                return 'review_name';
            }
        }

        return 'applied';
    }

    private function sameBaseline(string $table, int $id, string $target, array $r, array $fields): bool
    {
        $meta = DB::table('legacy_import_mappings')->where('source_system', self::SOURCE)->where('source_table', $table)->where('source_key', (string) $id)->where('target_table', $target)->value('metadata');
        $prior = json_decode($meta ?? '{}', true)['source'] ?? [];
        if ($prior === []) {
            return false;
        }
        foreach ($fields as $f) {
            if (! array_key_exists($f, $prior) || ($prior[$f] ?? null) != ($r[$f] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function checkExistingInvoice(int $id, int $invoiceId, array $h): string
    {
        $invoice = DB::table('invoices')->where('id', $invoiceId)->lockForUpdate()->first();
        $this->require($invoice !== null, 'mapped_document_missing');
        // An edit to invoice lines, ownership, status, or net amount requires a reconciliation decision.
        $source = DB::table('arkan_preview_rows')->where('environment', self::ENV)->where('source_table', 'wh_TransDetails')->where('operational_parent_id', $id)->pluck('payload')->map(fn ($r) => json_decode($r, true, 512, JSON_THROW_ON_ERROR))->filter(fn ($r) => (int) $r['Status'] === 1)->keyBy('DetailId');
        $native = DB::table('invoice_items')->where('invoice_id', $invoiceId)->get(['quantity', 'line_total', 'unit_price', 'line_snapshot']);
        $this->require($source->count() === $native->count(), 'mapped_invoice_lines_changed');
        foreach ($native as $line) {
            $snap = json_decode($line->line_snapshot ?? '{}', true);
            $r = $source->get($snap['source_detail_id'] ?? 0);
            $this->require($r !== null && (int) ($snap['source_item_id'] ?? 0) === (int) $r['ItemID'] && array_key_exists('Value', $r), 'mapped_invoice_line_identity_changed');
            $qty = abs((float) $r['Qty']) > 0.0005 ? abs((float) $r['Qty']) : abs((float) $r['TransPkgQty1']);
            $value = $this->money($r['Value']);
            $price = $this->money($r['Price'] ?? 0);
            if (abs($price) < 0.0005 && $qty > 0) {
                $price = round($value / $qty, 3);
            }
            $this->require(abs($qty - (float) $line->quantity) < 0.001 && abs($value - (float) $line->line_total) < 0.001 && abs($price - (float) $line->unit_price) < 0.001, 'mapped_invoice_line_amount_changed');
        }
        $this->require($this->sameBaseline('wh_TransHeader', $id, 'invoices', $h, ['Status', 'TransType', 'CustomerId', 'StoreId', 'TransDate', 'NetTotal', 'HdrDiscount', 'HdrTax']), 'mapped_invoice_header_changed_review');
        if ($this->sameBaseline('wh_TransHeader', $id, 'invoices', $h, ['Paid'])) {
            return 'unchanged';
        }
        $meta = DB::table('legacy_import_mappings')->where('source_system', self::SOURCE)->where('source_table', 'wh_TransHeader')->where('source_key', (string) $id)->where('target_table', 'invoices')->first();
        $prior = json_decode($meta->metadata ?? '{}', true)['source'] ?? [];
        $old = $this->money($prior['Paid'] ?? null);
        $paid = $this->money($h['Paid']);
        $this->require($paid >= 0, 'negative_paid');
        $this->require((int) $invoice->revision === 1 && (string) $invoice->status === 'issued' && abs((float) $invoice->total - $this->money($h['NetTotal'])) < 0.001, 'locally_modified_invoice');
        $payments = DB::table('payments')->where('invoice_id', $invoiceId)->lockForUpdate()->get();
        $owned = $payments->filter(fn ($p) => $p->provider === 'legacy_foodex' && $p->provider_reference === 'FDX-PAY-'.$id && $p->status === 'paid');
        $this->require($payments->count() === $owned->count() && $owned->count() <= 1 && ! DB::table('customer_account_ledger_entries')->where('invoice_id', $invoiceId)->whereNotIn('source', ['legacy_foodex_import', 'legacy_foodex_finance'])->exists(), 'local_payment_or_ledger_conflict');
        $p = $owned->first();
        $this->require(abs((float) ($p->amount ?? 0) - $old) < 0.001, 'legacy_payment_baseline_mismatch');
        if ($p && $paid <= 0.0005) {
            $this->require(! DB::table('legacy_finance_transactions')->where('payment_id', $p->id)->exists() && ! DB::table('collection_transactions')->where('payment_id', $p->id)->exists(), 'linked_payment_reversal_review');
            DB::table('payments')->where('id', $p->id)->update(['status' => 'cancelled', 'amount' => 0, 'updated_at' => now()]);
        } elseif ($p) {
            DB::table('payments')->where('id', $p->id)->update(['amount' => $paid, 'updated_at' => now()]);
        } elseif ($paid > 0.0005) {
            DB::table('payments')->insert(['order_id' => $invoice->order_id, 'invoice_id' => $invoiceId, 'provider' => 'legacy_foodex', 'provider_reference' => 'FDX-PAY-'.$id, 'status' => 'paid', 'amount' => $paid, 'currency' => 'EGP', 'metadata' => $this->json(['source_system' => self::SOURCE, 'source_header_id' => $id]), 'created_at' => $invoice->issued_at, 'updated_at' => now()]);
        }
        $snapshot = json_decode($invoice->commercial_snapshot ?? '{}', true);
        $snapshot['legacy_paid'] = $paid;
        $snapshot['reconciliation_pending'] = true;
        DB::table('invoices')->where('id', $invoiceId)->update(['payment_status_snapshot' => $paid <= 0.0005 ? 'unpaid' : ($paid >= (float) $invoice->total - 0.0005 ? 'paid' : 'partial'), 'commercial_snapshot' => $this->json($snapshot), 'updated_at' => now()]);
        foreach (['invoices', 'orders'] as $target) {
            $m = DB::table('legacy_import_mappings')->where('source_system', self::SOURCE)->where('source_table', 'wh_TransHeader')->where('source_key', (string) $id)->where('target_table', $target)->first();
            if ($m) {
                $v = json_decode($m->metadata, true);
                $v['source']['Paid'] = $paid;
                DB::table('legacy_import_mappings')->where('id', $m->id)->update(['metadata' => $this->json($v), 'source_hash' => hash('sha256', $this->json($v['source'])), 'updated_at' => now()]);
            }
        }

        return 'applied';
    }

    private const HISTORY_TYPES = [1, 2, 5, 7, 8, 11, 12, 13, 14, 15, 16, 17, 18, 22, 23];

    public function seedHistory(): int
    {
        $this->local();

        return DB::affectingStatement("INSERT IGNORE INTO arkan_operational_jobs(domain,source_id,status,created_at,updated_at)
        SELECT 'document',p.source_id,'pending',NOW(),NOW() FROM arkan_preview_rows p
        LEFT JOIN legacy_import_mappings m ON m.source_system='foodex_sqlserver' AND m.source_table='wh_TransHeader' AND m.source_key=CAST(p.source_id AS CHAR) AND m.target_table=CASE WHEN JSON_EXTRACT(p.payload,'$.TransType') IN(1,2) THEN 'legacy_procurement_documents' ELSE 'legacy_operational_documents' END
        WHERE p.environment='production' AND p.source_table='wh_TransHeader' AND JSON_EXTRACT(p.payload,'$.Status')=1 AND JSON_EXTRACT(p.payload,'$.TransType') IN(1,2,5,7,8,11,12,13,14,15,16,17,18,22,23) AND m.id IS NULL");
    }

    private function historical(int $id, array $h): string
    {
        $type = (int) $h['TransType'];
        $procurement = in_array($type, [1, 2], true);
        $table = $procurement ? 'legacy_procurement_documents' : 'legacy_operational_documents';
        $lineTable = $procurement ? 'legacy_procurement_document_lines' : 'legacy_operational_document_lines';
        $existing = $this->map('wh_TransHeader', $id, $table);
        if ($existing) {
            $doc = DB::table($table)->where('id', $existing)->where('source_system', self::SOURCE)->where('source_header_id', $id)->first();
            $this->require($doc !== null, 'mapped_history_document_missing');
            $this->require($this->sameBaseline('wh_TransHeader', $id, $table, $h, ['TransType', 'TransDate', 'StoreId', 'Status', 'Total', 'NetTotal']), 'mapped_history_changed_review');
            $source = DB::table('arkan_preview_rows')->where('environment', self::ENV)->where('source_table', 'wh_TransDetails')->where('operational_parent_id', $id)->pluck('payload')->map(fn ($r) => json_decode($r, true, 512, JSON_THROW_ON_ERROR))->filter(fn ($r) => (int) $r['Status'] === 1)->keyBy('DetailId');
            $native = DB::table($lineTable)->where('document_id', $existing)->get();
            $this->require($source->count() === $native->count(), 'mapped_history_lines_changed');
            foreach ($native as $line) {
                $r = $source->get($line->source_detail_id);
                $this->require($r !== null && (int) $r['ItemID'] === (int) $line->source_item_id && abs((float) $r['Qty'] - (float) $line->raw_quantity) < 0.001 && abs((float) $r['TransPkgQty1'] - (float) $line->base_quantity) < 0.001 && abs((float) $r['Value'] - (float) $line->line_value) < 0.001, 'mapped_history_line_changed');
            }

            return 'unchanged';
        }
        if ((int) $h['Status'] !== 1) {
            return 'excluded';
        }
        $this->require(array_key_exists('TransferHeaderID', $h) && array_key_exists('toStoreId', $h) && array_key_exists('ProductionId', $h), 'incomplete_operational_history_snapshot');
        $date = $this->date($h['TransDate']);
        $location = (int) $h['StoreId'];
        $w = $location > 0 ? $this->warehouse($location, $type) : null;
        $rules = [
            5 => ['damaged', -1, null, null], 7 => ['warehouse_transfer', 1, 'warehouse_transfer', 'to'], 8 => ['warehouse_transfer', -1, 'warehouse_transfer', 'from'],
            11 => ['inventory_addition', 1, null, null], 12 => ['inventory_deficit', -1, null, null],
            13 => ['car_transfer', 1, 'car_to', 'car_in'], 14 => ['car_transfer', -1, 'car_from', 'car_out'], 15 => ['car_transfer', -1, 'car_to', 'store_out'], 16 => ['car_transfer', 1, 'car_from', 'store_in'],
            17 => ['car_wrapper', 0, 'car_wrapper', 'upload'], 18 => ['car_wrapper', 0, 'car_wrapper', 'download'],
            22 => ['production', 1, 'production', 'output'], 23 => ['production', -1, 'production', 'material_issue'],
        ];
        $rule = $rules[$type] ?? null;
        $this->require($procurement || $rule !== null, 'unrecognized_history_type');
        $this->require($w !== null || (! $procurement && $rule[1] === 0), 'history_warehouse_missing');
        $this->require(! DB::table($table)->where('source_system', self::SOURCE)->where('source_header_id', $id)->exists(), 'unmapped_history_collision');
        $lines = DB::table('arkan_preview_rows')->where('environment', self::ENV)->where('source_table', 'wh_TransDetails')->where('operational_parent_id', $id)->pluck('payload')->map(fn ($s) => json_decode($s, true, 512, JSON_THROW_ON_ERROR))->filter(fn ($r) => (int) $r['Status'] === 1)->values()->all();
        $processed = [];
        $sum = 0.0;
        foreach ($lines as $l) {
            $this->require(array_key_exists('Value', $l) && array_key_exists('CostPrice', $l), 'incomplete_history_line');
            $product = $this->map('wh_Items', (int) $l['ItemID'], 'products');
            $this->require($product !== null && DB::table('products')->where('id', $product)->exists(), 'history_product_unmapped');
            $this->require(! $this->map('wh_TransDetails', (int) $l['DetailId'], $lineTable), 'history_detail_already_mapped');
            $sum += $this->money($l['Value']);
            $processed[] = [$l, $product];
        }
        $base = ['source_system' => self::SOURCE, 'source_header_id' => $id, 'source_trans_type' => $type, 'document_date' => substr($date, 0, 10), 'source_location_id' => $location ?: null, 'warehouse_id' => $w?->id, 'store_id' => $w?->store_id, 'gross_total' => $this->money($h['Total'] ?? 0), 'net_total' => $this->money($h['NetTotal'] ?? 0), 'document_number' => $h['DocTransNo'] ?? null, 'source_code' => $h['Code'] ?? null, 'reference_number' => $h['ReferenceNo'] ?? null, 'notes' => $h['Notes'] ?? null, 'source_payload' => $this->json($h), 'created_at' => $date, 'updated_at' => $date];
        if ($procurement) {
            $this->currency($h);
            $supplierSource = (int) $h['SupplierId'];
            $supplier = $this->map('wh_Suppliers', $supplierSource, 'enterprise_suppliers');
            $this->require($supplierSource <= 0 || $supplier !== null, 'history_supplier_unmapped');
            $base['gross_total'] = $lines ? round($sum, 3) : $base['gross_total'];
            $base += ['document_kind' => $type === 1 ? 'purchase' : 'purchase_return', 'source_supplier_id' => max(0, $supplierSource), 'supplier_id' => $supplier, 'currency_code' => 'EGP', 'paid_amount' => $this->money($h['Paid'] ?? 0), 'legacy_balance' => $this->money($h['Balance'] ?? 0), 'legacy_price_type' => $h['PriceType'] ?? null, 'legacy_pay_type' => $h['PayType'] ?? null];
        } else {
            [$kind,$sign,$family,$role] = $rule;
            $pairKey = match ($family) {
                'warehouse_transfer' => $h['TransferHeaderID'],'car_to','car_from','car_wrapper' => $h['CarHeaderId'],'production' => $h['ProductionId'],default => null
            };
            $base += ['movement_kind' => $kind, 'stock_sign' => $sign, 'source_target_location_id' => ((int) $h['toStoreId']) ?: null, 'source_transfer_header_id' => ((int) $h['TransferHeaderID']) ?: null, 'source_car_header_id' => ((int) $h['CarHeaderId']) ?: null, 'source_production_id' => ((int) $h['ProductionId']) ?: null, 'pair_family' => $family, 'pair_group_key' => (int) $pairKey > 0 ? (string) $pairKey : null, 'pair_role' => $role];
        }
        $docId = DB::table($table)->insertGetId($base);
        foreach ($processed as [$l,$product]) {
            $lineId = DB::table($lineTable)->insertGetId(['document_id' => $docId, 'source_detail_id' => $l['DetailId'], 'source_item_id' => $l['ItemID'], 'product_id' => $product, 'package' => $l['Package'] ?? null, 'raw_quantity' => $this->money($l['Qty'] ?? 0), 'base_quantity' => $this->money($l['TransPkgQty1'] ?? 0), 'unit_price' => $this->money($l['Price'] ?? 0), 'base_unit_price' => $this->money($l['TransPkgPrice1'] ?? 0), 'line_value' => $this->money($l['Value']), 'cost_price' => $this->money($l['CostPrice'] ?? 0), 'discount_total' => $this->money(($l['DetailDiscount1'] ?? 0) + ($l['DetailDiscount2'] ?? 0) + ($l['DetailDiscount3'] ?? 0)), 'tax_total' => $this->money($l['DetailTax'] ?? 0), 'source_payload' => $this->json($l), 'created_at' => now(), 'updated_at' => now()]);
            $this->bind('wh_TransDetails', (int) $l['DetailId'], $lineTable, $lineId, $l);
        }
        $this->bind('wh_TransHeader', $id, $table, $docId, $h);

        return 'applied';
    }

    private function document(int $id): string
    {
        $h = $this->row('wh_TransHeader', $id);
        $type = (int) $h['TransType'];
        if (in_array($type, self::HISTORY_TYPES, true)) {
            return $this->historical($id, $h);
        } if (! in_array($type, [3, 4, 19, 20], true)) {
            return 'excluded';
        }
        $return = in_array($type, [4, 20], true);
        $target = $return ? 'customer_account_ledger_entries' : 'invoices';
        $known = $this->map('wh_TransHeader', $id, $target);
        if ($known) {
            if (! $return) {
                return $this->checkExistingInvoice($id, $known, $h);
            }
            $this->require(DB::table($target)->where('id', $known)->exists(), 'mapped_document_missing');
            $this->require($this->sameBaseline('wh_TransHeader', $id, $target, $h, ['Status', 'TransType', 'CustomerId', 'StoreId', 'TransDate', 'NetTotal', 'Paid']), 'mapped_document_changed_review');

            return 'unchanged';
        }
        if ((int) $h['Status'] !== 1) {
            return 'excluded';
        }
        $this->currency($h);
        $date = $this->date($h['TransDate']);
        [$c,$bid,$pid,$account] = $this->customer((int) $h['CustomerId']);
        $w = $this->warehouse((int) $h['StoreId'], $type);
        $storeId = (int) $w->store_id;
        $net = $this->money($h['NetTotal']);
        $paid = $this->money($h['Paid']);
        if ($return) {
            $this->require(array_key_exists('SalesHeaderId', $h), 'incomplete_return_snapshot');
            $original = (int) $h['SalesHeaderId'];
            $invoice = $this->map('wh_TransHeader', $original, 'invoices');
            $order = $this->map('wh_TransHeader', $original, 'orders');
            if ($original > 0) {
                $this->require($invoice !== null && DB::table('invoices')->where('id', $invoice)->where('b2b_customer_id', $bid)->exists(), 'return_invoice_unresolved');
            }
            $amount = abs($net) > 0.0005 ? abs($net) : abs($this->money($h['Total']));
            if ($amount <= 0.0005) {
                return 'excluded';
            }
            $ref = 'FDX-RETURN-'.$type.'-'.$id;
            $this->require(! DB::table('customer_account_ledger_entries')->where('reference', $ref)->exists(), 'return_reference_exists');
            $entry = DB::table('customer_account_ledger_entries')->insertGetId(['b2b_customer_id' => $bid, 'store_id' => $storeId, 'invoice_id' => $invoice, 'order_id' => $order, 'entry_type' => 'return', 'reference' => $ref, 'description' => 'Legacy Foodex return / source header '.$id, 'debit' => 0, 'credit' => $amount, 'currency' => 'EGP', 'source' => 'legacy_foodex_import', 'metadata' => $this->json(['source_system' => self::SOURCE, 'source_header_id' => $id]), 'occurred_at' => $date, 'created_at' => $date]);
            $this->bind('wh_TransHeader', $id, $target, $entry, $h);

            return 'applied';
        }
        $this->require($net >= 0 && $paid >= 0, 'negative_sale_amount');
        foreach (['HdrDiscount', 'HdrTax', 'HdrAddition', 'PaidCash', 'PaidByVisa', 'Periodterm'] as $field) {
            $this->require(array_key_exists($field, $h), 'incomplete_header_snapshot');
        }
        $lines = DB::table('arkan_preview_rows')->where('environment', self::ENV)->where('source_table', 'wh_TransDetails')->where('operational_parent_id', $id)->pluck('payload')->map(fn ($s) => json_decode($s, true, 512, JSON_THROW_ON_ERROR))->filter(fn ($r) => (int) $r['Status'] === 1)->values()->all();
        if ($lines === [] && abs($net) < 0.0005 && abs($paid) < 0.0005 && abs($this->money($h['Total'])) < 0.0005) {
            return 'excluded';
        } $this->require($lines !== [], 'invoice_lines_missing');
        $prepared = [];
        $subtotal = 0.0;
        foreach ($lines as $l) {
            $this->require(array_key_exists('Value', $l) && array_key_exists('DetailDiscount1', $l), 'incomplete_line_snapshot');
            $productId = $this->map('wh_Items', (int) $l['ItemID'], 'products');
            $p = $productId ? DB::table('products')->join('catalogs', 'catalogs.id', '=', 'products.catalog_id')->where('products.id', $productId)->where('catalogs.store_id', $storeId)->whereRaw('LOWER(catalogs.channel)=?', ['b2b'])->first(['products.id', 'products.sku', 'products.name']) : null;
            $this->require($p !== null, 'invoice_product_unmapped');
            $raw = abs($this->money($l['Qty'] ?? 0));
            $base = abs($this->money($l['TransPkgQty1'] ?? 0));
            $qty = $raw > 0.0005 ? $raw : $base;
            $total = $this->money($l['Value'] ?? 0);
            $this->require($qty > 0 || abs($total) < 0.0005, 'invalid_invoice_quantity');
            $price = $this->money($l['Price'] ?? 0);
            if (abs($price) < 0.0005 && $qty > 0) {
                $price = round($total / $qty, 3);
            }
            $discount = $this->money(($l['DetailDiscount1'] ?? 0) + ($l['DetailDiscount2'] ?? 0) + ($l['DetailDiscount3'] ?? 0));
            $prepared[] = [$l, $p, $qty, $price, $total, $discount, $raw > 0 && $base > 0 ? round($base / $raw, 3) : 1.0];
            $subtotal += $total;
        }
        if (abs($net) < 0.0005 && abs($subtotal) < 0.0005 && abs($paid) < 0.0005) {
            return 'excluded';
        }
        $orderNo = 'FDX-ORDER-'.$type.'-'.$id;
        $invoiceNo = 'FDX-INVOICE-'.$type.'-'.$id;
        $this->require(! $this->map('wh_TransHeader', $id, 'orders') && ! DB::table('orders')->where('order_number', $orderNo)->exists() && ! DB::table('invoices')->where('invoice_number', $invoiceNo)->exists(), 'unmapped_document_number_collision');
        $discount = abs($this->money($h['HdrDiscount'] ?? 0));
        $tax = $this->money($h['HdrTax'] ?? 0);
        $tier = $this->map('wh_PriceTypes', (int) $h['PriceType'], 'b2b_price_tiers');
        $tierCode = $tier ? DB::table('b2b_price_tiers')->where('id', $tier)->value('code') : null;
        $payMethod = (float) $h['PaidByVisa'] > 0 ? ((float) $h['PaidCash'] > 0 ? 'legacy_mixed' : 'card') : ((float) $h['PaidCash'] > 0 ? 'cash' : 'legacy_pay_type_'.(int) $h['PayType']);
        $snapshot = $this->json(['source_system' => self::SOURCE, 'source_table' => 'wh_TransHeader', 'source_header_id' => $id, 'source_trans_type' => $type, 'legacy_total' => $h['Total'], 'legacy_net_total' => $net, 'legacy_paid' => $paid, 'legacy_balance' => $h['Balance'], 'reconciliation_pending' => true]);
        $shared = ['store_id' => $storeId, 'customer_id' => $c->id, 'b2b_customer_id' => $bid, 'channel' => 'b2b', 'currency' => 'EGP', 'subtotal' => round($subtotal, 3), 'discount_total' => $discount, 'delivery_total' => 0, 'tax_total' => $tax, 'b2b_account_id_snapshot' => $account, 'price_tier_id_snapshot' => $tier, 'price_tier_code_snapshot' => $tierCode, 'created_at' => $date, 'updated_at' => $date];
        $orderId = DB::table('orders')->insertGetId($shared + ['warehouse_id' => $w->id, 'order_number' => $orderNo, 'status' => 'completed', 'grand_total' => $net, 'payment_method' => $payMethod, 'pricing_snapshot' => $snapshot, 'commercial_locked_at' => $date]);
        $due = (int) $h['Periodterm'] > 0 ? (new \DateTimeImmutable($date))->modify('+'.min((int) $h['Periodterm'], 36500).' days')->format('Y-m-d H:i:s') : null;
        $invoiceId = DB::table('invoices')->insertGetId($shared + ['order_id' => $orderId, 'platform_customer_id' => $pid, 'invoice_number' => $invoiceNo, 'status' => 'issued', 'total' => $net, 'issued_at' => $date, 'due_at' => $due, 'order_number_snapshot' => $orderNo, 'store_name_snapshot' => DB::table('stores')->where('id', $storeId)->value('name'), 'customer_name_snapshot' => $c->name, 'customer_email_snapshot' => $c->email, 'customer_phone_snapshot' => $c->phone, 'payment_method_snapshot' => $payMethod, 'payment_status_snapshot' => $paid <= 0.0005 ? 'unpaid' : ($paid >= $net - 0.0005 ? 'paid' : 'partial'), 'commercial_snapshot' => $snapshot, 'revision' => 1]);
        foreach ($prepared as [$l,$p,$qty,$price,$total,$lineDiscount,$conversion]) {
            $common = ['product_id' => $p->id, 'sku_snapshot' => $p->sku, 'quantity' => $qty, 'unit_price' => $price, 'line_total' => $total, 'base_unit_price_snapshot' => $this->money($l['TransPkgPrice1'] ?? 0), 'line_discount_total' => $lineDiscount, 'line_tax_total' => $this->money($l['DetailTax'] ?? 0), 'currency' => 'EGP', 'quantity_conversion_factor' => $conversion, 'b2b_account_id_snapshot' => $account, 'price_tier_id_snapshot' => $tier, 'price_tier_code_snapshot' => $tierCode, 'created_at' => $date, 'updated_at' => $date];
            $orderLine = DB::table('order_items')->insertGetId($common + ['order_id' => $orderId, 'name_snapshot' => $p->name, 'selling_unit_code_snapshot' => 'LEGACY-PKG-'.(int) $l['Package']]);
            $invoiceLine = DB::table('invoice_items')->insertGetId($common + ['invoice_id' => $invoiceId, 'description' => $p->name, 'line_snapshot' => $this->json(['source_system' => self::SOURCE, 'source_table' => 'wh_TransDetails', 'source_detail_id' => $l['DetailId'], 'source_header_id' => $id, 'source_item_id' => $l['ItemID'], 'package' => $l['Package'], 'legacy_value' => $total, 'raw_qty' => $l['Qty'], 'base_qty' => $l['TransPkgQty1']])]);
            $this->bind('wh_TransDetails', (int) $l['DetailId'], 'invoice_items', $invoiceLine, $l);
            $this->bind('wh_TransDetails', (int) $l['DetailId'], 'order_items', $orderLine, $l);
        }
        DB::table('order_status_history')->insert(['order_id' => $orderId, 'store_id' => $storeId, 'from_status' => null, 'to_status' => 'completed', 'note' => 'legacy_foodex_import', 'created_at' => $date, 'updated_at' => $date]);
        if ($paid > 0.0005) {
            DB::table('payments')->insert(['order_id' => $orderId, 'invoice_id' => $invoiceId, 'provider' => 'legacy_foodex', 'provider_reference' => 'FDX-PAY-'.$id, 'status' => 'paid', 'amount' => $paid, 'currency' => 'EGP', 'metadata' => $snapshot, 'created_at' => $date, 'updated_at' => $date]);
        }
        $this->bind('wh_TransHeader', $id, 'orders', $orderId, $h);
        $this->bind('wh_TransHeader', $id, 'invoices', $invoiceId, $h);

        return 'applied';
    }

    private function finance(int $id): string
    {
        $r = $this->row('wh_PrTrans', $id);
        $type = (int) $r['PrTransType'];
        $old = $this->map('wh_PrTrans', $id, 'legacy_finance_transactions');
        if ($old) {
            $this->require(DB::table('legacy_finance_transactions')->where('id', $old)->where('source_system', self::SOURCE)->where('source_id', $id)->exists(), 'mapped_finance_missing');
            $this->require($this->sameBaseline('wh_PrTrans', $id, 'legacy_finance_transactions', $r, ['Status', 'PrTransType', 'TransVal', 'CustomerId', 'InvHeaderID', 'TransDate']), 'mapped_finance_changed_review');

            return 'unchanged';
        }
        if ((int) $r['Status'] !== 1) {
            return 'excluded';
        }
        $this->currency($r);
        $date = $this->date($r['TransDate']);
        $amount = $this->money($r['TransVal']);
        $this->require($amount >= 0, 'negative_finance_amount');
        $header = (int) ($r['InvHeaderID'] ?? 0);
        $cid = (int) ($r['CustomerId'] ?? 0);
        $sid = (int) ($r['SupplierId'] ?? 0);
        $class = match ($type) {
            1 => $header > 0 ? 'invoice_receipt_duplicate' : 'account_receipt',2 => 'customer_refund',6 => 'cheque_receipt',7 => 'cheque_payment',default => throw new DomainException('unknown_payment_type')
        };
        $bid = null;
        $invoice = null;
        $order = null;
        $payment = null;
        $entry = null;
        $effect = 'none';
        $storeId = null;
        if ($cid > 0) {
            [, $bid] = $this->customer($cid);
        }
        if ((int) ($r['StoreId'] ?? 0) > 0) {
            $storeId = $this->warehouse((int) $r['StoreId'])->store_id;
        }
        if ($class === 'invoice_receipt_duplicate') {
            $invoice = $this->map('wh_TransHeader', $header, 'invoices');
            $order = $this->map('wh_TransHeader', $header, 'orders');
            $inv = $invoice ? DB::table('invoices')->where('id', $invoice)->first() : null;
            $this->require($inv !== null && $bid !== null && (int) $inv->b2b_customer_id === $bid, 'receipt_invoice_owner_unresolved');
            $storeId = $inv->store_id;
            $p = DB::table('payments')->where('invoice_id', $invoice)->where('provider', 'legacy_foodex')->where('provider_reference', 'FDX-PAY-'.$header)->first();
            $this->require($p !== null, 'receipt_settlement_missing');
            $payment = (int) $p->id;
            $effect = 'existing_payment_credit_authoritative';
            if (abs((float) $p->amount - $amount) > 0.050) {
                $class = 'invoice_receipt_variance';
            }
        } elseif (in_array($class, ['account_receipt', 'cheque_receipt', 'customer_refund'], true) && $amount > 0.0005) {
            $this->require($bid !== null, 'finance_customer_unmapped');
            if ($class === 'customer_refund' && $header > 0) {
                $return = $this->map('wh_TransHeader', $header, 'customer_account_ledger_entries');
                $line = $return ? DB::table('customer_account_ledger_entries')->where('id', $return)->where('b2b_customer_id', $bid)->where('entry_type', 'return')->first() : null;
                $this->require($line !== null, 'refund_return_unresolved');
                $invoice = $line->invoice_id;
                $order = $line->order_id;
                $storeId = $line->store_id;
            }
            $effect = $class === 'customer_refund' ? 'debit' : 'credit';
            $ref = 'FDX-PR-'.$id;
            $this->require(! DB::table('customer_account_ledger_entries')->where('reference', $ref)->exists(), 'finance_reference_exists');
            $entry = DB::table('customer_account_ledger_entries')->insertGetId(['b2b_customer_id' => $bid, 'store_id' => $storeId, 'invoice_id' => $invoice, 'order_id' => $order, 'entry_type' => $effect === 'debit' ? 'refund' : 'payment', 'reference' => $ref, 'description' => 'Legacy Foodex '.$class.' / PrTrans '.$id, 'debit' => $effect === 'debit' ? $amount : 0, 'credit' => $effect === 'credit' ? $amount : 0, 'currency' => 'EGP', 'source' => 'legacy_foodex_finance', 'metadata' => $this->json(['source_system' => self::SOURCE, 'source_id' => $id, 'classification' => $class]), 'occurred_at' => $date, 'created_at' => $date]);
            $this->bind('wh_PrTrans', $id, 'customer_account_ledger_entries', $entry, $r);
        }
        $supplier = $sid > 0 ? $this->map('wh_Suppliers', $sid, 'enterprise_suppliers') : null;
        $lookup = $this->row('wh_PrTransTypes', $type);
        $this->require(! DB::table('legacy_finance_transactions')->where('source_system', self::SOURCE)->where('source_id', $id)->exists(), 'finance_source_key_collision');
        $fid = DB::table('legacy_finance_transactions')->insertGetId(['source_system' => self::SOURCE, 'source_id' => $id, 'source_type' => $type, 'classification' => $class, 'type_name_ar' => $lookup['PrTypeName'] ?? null, 'type_name_en' => $lookup['PrTypeNameEn'] ?? null, 'transaction_date' => substr($date, 0, 10), 'receipt_number' => $r['ReceiptNo'] ?? null, 'amount' => $amount, 'source_customer_id' => $cid ?: null, 'b2b_customer_id' => $bid, 'source_supplier_id' => $sid ?: null, 'supplier_id' => $supplier, 'source_account_id' => ((int) ($r['AccountID'] ?? 0)) ?: null, 'source_invoice_header_id' => $header ?: null, 'invoice_id' => $invoice, 'order_id' => $order, 'store_id' => $storeId, 'payment_id' => $payment, 'ledger_entry_id' => $entry, 'payment_type' => $r['PaymentType'] ?? null, 'pay_type' => $r['PayType'] ?? null, 'cash_box_no' => ((int) ($r['CashBoxNo'] ?? 0)) ?: null, 'bank_id' => ((int) ($r['BankId'] ?? 0)) ?: null, 'gl_posted' => (int) ($r['GlPosted'] ?? 0) === 1, 'gl_entry_header_id' => ((int) ($r['glEntryHeaderId'] ?? 0)) ?: null, 'balance_effect' => $effect, 'source_payload' => $this->json($r), 'created_at' => now(), 'updated_at' => now()]);
        $this->bind('wh_PrTrans', $id, 'legacy_finance_transactions', $fid, $r);
        if ($payment) {
            $this->bind('wh_PrTrans', $id, 'payments', $payment, $r);
        }

        return 'applied';
    }
}
