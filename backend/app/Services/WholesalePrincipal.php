<?php

namespace App\Services;

use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\CanonicalWarehouseConfigurationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class WholesalePrincipal
{
    public const STORE_CODE = 'FOODEX-WHOLESALE';

    public const WAREHOUSE_CODE = 'FOODEX-WHOLESALE-MAIN';

    public function storeId(): int
    {
        return DB::transaction(function (): int {
            $typeId = DB::table('store_types')->where('code', 'B2B')->value('id');
            if ($typeId === null) {
                $typeId = DB::table('store_types')->insertGetId([
                    'code' => 'B2B',
                    'name' => 'Wholesale',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $canonical = DB::table('stores')
                ->where('code', self::STORE_CODE)
                ->where('store_type_id', $typeId)
                ->first(['id', 'is_active']);

            if ($canonical !== null) {
                if (! (bool) $canonical->is_active) {
                    DB::table('stores')->where('id', $canonical->id)->update([
                        'is_active' => true,
                        'updated_at' => now(),
                    ]);
                }

                return (int) $canonical->id;
            }

            $existing = DB::table('stores')
                ->where('store_type_id', $typeId)
                ->where('is_active', true)
                ->where('code', '!=', 'SYSTEM-LEGACY-QUARANTINE')
                ->orderBy('id')
                ->first(['id']);

            if ($existing !== null) {
                DB::table('stores')->where('id', $existing->id)->update([
                    'code' => self::STORE_CODE,
                    'updated_at' => now(),
                ]);

                return (int) $existing->id;
            }

            return (int) DB::table('stores')->insertGetId([
                'store_type_id' => $typeId,
                'code' => self::STORE_CODE,
                'name' => 'FOODEX Wholesale',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function warehouseId(): int
    {
        $storeId = $this->storeId();
        // Approved persisted selector first, env fallback, never arbitrary.
        $sourceKey = app(ArkanIntegrationSettings::class)->canonicalWarehouseSourceKey();

        // Local warehouse fallback is a test fixture only. Every real
        // environment (staging included) must resolve the configured Arkan
        // warehouse below, otherwise B2B stock reads an empty local
        // warehouse and catalog/checkout report zero stock.
        if ($sourceKey === '' && app()->environment('testing')) {
            $testWarehouse = DB::table('warehouses')
                ->where('store_id', $storeId)
                ->where('code', self::WAREHOUSE_CODE)
                ->where('is_active', true)
                ->value('id');

            $testWarehouse ??= DB::table('warehouses')
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id');

            if ($testWarehouse !== null) {
                return (int) $testWarehouse;
            }

            return DB::transaction(function () use ($storeId): int {
                $canonical = DB::table('warehouses')
                    ->where('code', self::WAREHOUSE_CODE)
                    ->first(['id']);

                if ($canonical !== null) {
                    DB::table('warehouses')->where('id', $canonical->id)->update([
                        'store_id' => $storeId,
                        'is_active' => true,
                        'updated_at' => now(),
                    ]);

                    return (int) $canonical->id;
                }

                return (int) DB::table('warehouses')->insertGetId([
                    'store_id' => $storeId,
                    'code' => self::WAREHOUSE_CODE,
                    'name' => 'FOODEX Wholesale Main Warehouse',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }, 3);
        }

        if ($sourceKey === '') {
            throw new CanonicalWarehouseConfigurationException(
                'Canonical Arkan warehouse is not configured: select a mapped warehouse in Arkan integration settings, or ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY must be configured before B2B catalog or checkout.',
            );
        }

        if (! Schema::hasTable('arkan_import_links')) {
            throw new CanonicalWarehouseConfigurationException('Arkan warehouse mapping is unavailable; run Arkan warehouse sync, then select the canonical warehouse in Arkan integration settings.');
        }

        $warehouseId = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Stores')
            ->where('source_key', $sourceKey)
            ->where('target_table', 'warehouses')
            ->where('scope_key', 'global')
            ->value('target_id');

        if ($warehouseId === null) {
            throw new CanonicalWarehouseConfigurationException(
                sprintf('Configured Arkan warehouse source key %s is not mapped; select a mapped active warehouse in Arkan integration settings.', $sourceKey),
            );
        }

        $warehouse = DB::table('warehouses')
            ->where('id', (int) $warehouseId)
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->first(['id']);

        if ($warehouse === null) {
            throw new CanonicalWarehouseConfigurationException('Configured Arkan warehouse is not active in the wholesale store; select a mapped active warehouse in Arkan integration settings.');
        }

        return (int) $warehouse->id;
    }
}
