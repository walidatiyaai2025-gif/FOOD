<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;

final class ArkanStockAuthority
{
    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanStockObservations $observations,
    ) {}

    /** Only linked products can use Arkan stock as an active runtime authority. */
    public function isManaged(int $productId): bool
    {
        $state = $this->settings->snapshot();
        if (! app(ArkanGateService::class)->allowsRuntimeAuthority()
            || ! $state['enabled'] || ! $state['products_enabled'] || ! $state['stock_authority_enabled']) {
            return false;
        }

        return DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)->exists();
    }

    /**
     * null = native FOODEX is authoritative; float = constrained Arkan saleability.
     * Only applies to previously mapped B2B products and a mapped Arkan source warehouse.
     */
    public function availableForWarehouse(
        int $productId,
        int $warehouseId,
        float $nativeAvailable,
        float $currentReserved,
    ): ?float {
        if (! $this->isManaged($productId)) {
            return null;
        }

        $state = $this->settings->snapshot();
        $sourceKeys = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)
            ->distinct()->limit(2)->pluck('source_key');
        if ($sourceKeys->count() !== 1) {
            // A missing or ambiguous Arkan identity cannot authorize a sale.
            return 0.0;
        }
        $sourceKey = (string) $sourceKeys->first();
        if (app(ArkanSourceIdentityGuard::class)
            ->conflicts('wh_Items', $sourceKey, 'products', $productId)) {
            return 0.0;
        }

        // Never infer which Arkan warehouse owns a FOODEX principal warehouse.
        $warehouseKeyMap = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
            foreach (DB::table($mappingTable)
                ->where('source_system', 'foodex_sqlserver')
                ->where('source_table', 'wh_Stores')
                ->where('target_table', 'warehouses')
                ->where('target_id', $warehouseId)
                ->distinct()->limit(3)->pluck('source_key') as $key) {
                $warehouseKeyMap[(string) $key] = true;
            }
        }
        $warehouseSources = collect(array_keys($warehouseKeyMap));
        if ($warehouseSources->count() !== 1) {
            // A mapped warehouse must have exactly one Arkan source identity.
            // Missing/ambiguous provenance must not authorize stock.
            return 0.0;
        }

        $current = $this->observations->currentAllocation(
            $sourceKey,
            (string) $warehouseSources->first(),
            (int) $state['stock_allocation_percent'],
            (string) $currentReserved,
            expectedProductId: $productId,
        );

        // Stale/missing source: fail closed for integrated products, never expose phantom stock.
        // Arkan physical stock is authoritative; never let stale native inventory cap it.
        return max(0.0, (float) $current['saleable']);
    }
}
