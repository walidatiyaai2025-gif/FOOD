<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enforces B2B sales representative -> customer data isolation based on the latest
 * verified `arkan_rep_assignment_events` sequence per customer.
 */
final class ArkanRepresentativeScopeService
{
    /** @return list<int> */
    public function customerIdsForDriver(int $driverId): array
    {
        $repKey = DB::table('legacy_import_mappings')
            ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
            ->where('source_table', 'wh_SalesReps')
            ->where('target_table', 'drivers')
            ->where('target_id', $driverId)
            ->value('source_key');

        if ($repKey === null || ! Schema::hasTable('arkan_sales_representatives') || ! Schema::hasTable('arkan_rep_assignment_events')) {
            return [];
        }

        $repId = DB::table('arkan_sales_representatives')
            ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
            ->where('source_key', (string) $repKey)
            ->value('id');

        if ($repId === null) {
            return [];
        }

        // Only return customers whose latest assignment event currently points to this representative.
        $latestIds = DB::table('arkan_rep_assignment_events')
            ->selectRaw('MAX(id) as max_id')
            ->groupBy('b2b_customer_id');

        return DB::table('arkan_rep_assignment_events as ev')
            ->joinSub($latestIds, 'latest', 'latest.max_id', '=', 'ev.id')
            ->where('ev.representative_id', (int) $repId)
            ->pluck('ev.b2b_customer_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function canDriverAccessCustomer(int $driverId, int $b2bCustomerId): bool
    {
        return in_array($b2bCustomerId, $this->customerIdsForDriver($driverId), true);
    }
}
