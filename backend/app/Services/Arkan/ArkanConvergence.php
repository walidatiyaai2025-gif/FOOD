<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ArkanConvergence
{
    public function enqueue(int $customerId): void
    {
        if (! app()->environment('local') && ! app(ArkanOperationalAccess::class)->canRead()) {
            return;
        }
        if (! DB::table('customers')->where('id', $customerId)->where('type', 'b2b')->exists()) {
            return;
        } foreach (['arkan_import_links', 'legacy_import_mappings'] as $map) {
            if (DB::table($map)->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Customers')->where('target_table', 'customers')->where('target_id', $customerId)->exists()) {
                return;
            }
        }
        DB::table('arkan_customer_outbox')->insertOrIgnore(['environment' => 'production', 'customer_id' => $customerId, 'idempotency_key' => (string) Str::uuid(), 'status' => 'blocked', 'reason' => 'writer_not_approved', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function state(string $scope): array
    {
        $v = DB::table('arkan_convergence_state')->where('scope', $scope)->value('state');

        return $v ? json_decode($v, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function save(string $scope, array $state): void
    {
        DB::table('arkan_convergence_state')->updateOrInsert(['scope' => $scope], ['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    public function failure(string $scope, \Throwable $e): void
    {
        $s = $this->state($scope);
        $s['failure_count'] = ($s['failure_count'] ?? 0) + 1;
        $s['last_error'] = get_class($e);
        $s['last_failure'] = now()->toIso8601String();
        $this->save($scope, $s);
    }

    public function health(): array
    {
        return ['export_enabled' => (bool) DB::table('arkan_convergence_settings')->where('environment', 'production')->value('customer_export'), 'writer_ready' => false, 'blocked' => DB::table('arkan_customer_outbox')->where('status', 'blocked')->count(), 'states' => DB::table('arkan_convergence_state')->get(['scope', 'state', 'updated_at'])];
    }

    public function scanNativeCustomers(): array
    {
        if (! app()->environment('local') && ! app(ArkanOperationalAccess::class)->canRead()) {
            return ['disabled' => true, 'enqueued' => 0, 'writer_ready' => false];
        }
        $scope = 'customer.outbox.scan';
        $s = $this->state($scope);
        // First run must include native customers registered before the scheduler
        // started. Subsequent runs retain a five-minute overlap for commits that
        // became visible during the previous scan. Outbox rows are idempotent.
        $since = $s['since'] ?? null;
        $nextSince = now()->subMinutes(5)->toDateTimeString();
        $n = 0;
        $query = DB::table('customers as c')->join('platform_customers as p', 'p.legacy_customer_id', '=', 'c.id')
            ->where('c.type', 'b2b')->where('p.origin_channel', 'b2b')->where('p.registration_source', '!=', 'import')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('arkan_import_links as l')->where('l.source_system', 'foodex_sqlserver')->where('l.source_table', 'wh_Customers')->where('l.target_table', 'customers')->whereColumn('l.target_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('legacy_import_mappings as l')->where('l.source_system', 'foodex_sqlserver')->where('l.source_table', 'wh_Customers')->where('l.target_table', 'customers')->whereColumn('l.target_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('arkan_customer_outbox as o')->where('o.environment', 'production')->whereColumn('o.customer_id', 'c.id'));
        if ($since !== null) {
            $query->where('c.created_at', '>=', $since);
        }
        $query->select('c.id')->chunkById(100, function ($rs) use (&$n) {
                foreach ($rs as $r) {
                    $this->enqueue((int) $r->id);
                    $n++;
                }
            }, 'c.id', 'id');
        $result = ['since' => $nextSince, 'previous_window_start' => $since, 'last_success' => now()->toIso8601String(), 'enqueued' => $n, 'writer_ready' => false];
        $this->save($scope, $result);

        return $result;
    }
}
