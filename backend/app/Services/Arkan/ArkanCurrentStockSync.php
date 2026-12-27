<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ArkanCurrentStockSync
{
    public function run(): array
    {
        app(ArkanOperationalAccess::class)->assertRead();
        $lock = Cache::lock('arkan.current.stock', 180);
        if (! $lock->get()) {
            return ['busy' => true];
        }
        try {
            $connection = app(ArkanIntegrationSettings::class)->connection('production');
            $rows = ($connection['mode'] ?? 'direct_sql') === 'connector_api'
                ? app(ArkanConnectorSource::class)->currentStockSnapshot($connection)
                : app(ArkanDirectSqlSource::class)->currentStockSnapshot($connection);
            $now = CarbonImmutable::now();
            $batch = [];
            $seen = [];
            foreach ($rows as $r) {
                $item = filter_var($r['ItemID'] ?? null, FILTER_VALIDATE_INT);
                $location = filter_var($r['StoreId'] ?? null, FILTER_VALIDATE_INT);
                $car = (int) ($r['IsCarTrans'] ?? -1);
                $qty = $r['CurrentStock'] ?? null;
                if ($car === -1) {
                    throw new \RuntimeException('Ambiguous or unknown stock location mapping');
                }
                if (! $item || ! $location || ! in_array($car, [0, 1], true) || ! is_numeric($qty) || ! is_finite((float) $qty)) {
                    throw new \RuntimeException('Invalid canonical stock row');
                }
                $key = $item.':'.$location.':'.$car;
                if (isset($seen[$key])) {
                    throw new \RuntimeException('Duplicate canonical stock composite key');
                }
                $seen[$key] = true;
                $batch[] = ['environment' => 'production', 'source_item_id' => $item, 'source_location_id' => $location, 'is_car' => $car, 'quantity' => round((float) $qty, 3), 'source_location_code' => mb_substr((string) ($r['StoreCode'] ?? ''), 0, 100), 'observed_at' => $now];
            }
            // Replace only the shadow snapshot after successful complete validation; never overwrite native reservations.
            if ($batch === []) {
                throw new \RuntimeException('Empty current stock snapshot; previous data retained.');
            }
            // This is the canonical source used by the existing legacy stock importer.
            // Record shadow observations by validated item/location identity; never write native inventory or reservations.
            $products = DB::table('arkan_import_links')->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Items')->where('target_table', 'products')->where('scope_key', 'global')->pluck('target_id', 'source_key')->all();
            $legacy = DB::table('legacy_import_mappings')->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Items')->where('target_table', 'products')->pluck('target_id', 'source_key')->all();
            $locations = [];
            $conflictedLocations = [];
            foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
                $query = DB::table($mappingTable.' as m')
                    ->join('warehouses as w', 'w.id', '=', 'm.target_id')
                    ->join('stores as s', 's.id', '=', 'w.store_id')
                    ->join('store_types as t', 't.id', '=', 's.store_type_id')
                    ->where('m.source_system', 'foodex_sqlserver')
                    ->whereIn('m.source_table', ['wh_Stores', 'wh_Cars'])
                    ->where('m.target_table', 'warehouses')
                    ->where('t.code', 'B2B');
                if ($mappingTable === 'arkan_import_links') {
                    $query->where('m.scope_key', 'global');
                }
                foreach ($query->get(['m.source_table', 'm.source_key', 'm.target_id']) as $r) {
                    $locKey = $r->source_table.':'.$r->source_key;
                    if (isset($locations[$locKey]) && $locations[$locKey] !== (int) $r->target_id) {
                        $conflictedLocations[$locKey] = true;
                        unset($locations[$locKey]);

                        continue;
                    }
                    if (! isset($conflictedLocations[$locKey])) {
                        $locations[$locKey] = (int) $r->target_id;
                    }
                }
            }
            $nativeProducts = DB::table('products')->join('catalogs', 'catalogs.id', '=', 'products.catalog_id')->whereRaw('LOWER(catalogs.channel)=?', ['b2b'])->pluck('products.id')->flip()->all();
            $observation = app(ArkanStockObservations::class);
            $mapped = 0;
            $observations = [];
            $unmapped = 0;
            $namespaceFallback = 0;
            foreach ($batch as $r) {
                $item = $r['source_item_id'];
                $loc = $r['source_location_id'];
                $table = $r['is_car'] === 1 ? 'wh_Cars' : 'wh_Stores';
                $p = $products[$item] ?? $legacy[$item] ?? null;
                $alternate = $table === 'wh_Cars' ? 'wh_Stores' : 'wh_Cars';
                if (! isset($locations[$table.':'.$loc]) && isset($locations[$alternate.':'.$loc])) {
                    // Retain the shadow row for reconciliation, but never authorize a different warehouse namespace.
                    $namespaceFallback++;
                    $unmapped++;

                    continue;
                }
                if (! $p || ! isset($nativeProducts[$p]) || ! isset($locations[$table.':'.$loc]) || (isset($products[$item],$legacy[$item]) && (int) $products[$item] !== (int) $legacy[$item])) {
                    $unmapped++;

                    continue;
                }
                $key = $table === 'wh_Cars' ? 'wh_Cars:'.$loc : (string) $loc;
                $mapped++;
                $observations[] = ['product_id' => (int) $p, 'source_item_key' => (string) $item, 'source_warehouse_key' => $key, 'source_quantity' => (string) $r['quantity']];
            }
            $written = DB::transaction(function () use ($batch, $observations, $observation, $now): int {
                app(ArkanOperationalAccess::class)->assertRead();
                DB::table('arkan_current_stock_preview')->where('environment', 'production')->delete();
                foreach (array_chunk($batch, 500) as $chunk) {
                    DB::table('arkan_current_stock_preview')->insert($chunk);
                }

                return $observation->appendSnapshot($observations, $now);
            }, 3);

            $settings = app(ArkanIntegrationSettings::class)->snapshot();
            $gate = app(ArkanGateService::class);
            $nativeStockApplied = 0;
            if ($namespaceFallback === 0
                && ($settings['enabled'] ?? false)
                && ($settings['products_enabled'] ?? false)
                && $gate->allowsScheduledApply()) {
                $nativeStockApplied = app(ArkanParityEngineService::class)
                    ->applyAuthoritativeArkanSnapshots('production', 'stock')['stock_corrected'];
            }

            $nativeStockAuthority = $gate->allowsRuntimeAuthority()
                && ($settings['enabled'] ?? false)
                && ($settings['products_enabled'] ?? false)
                && ($settings['stock_authority_enabled'] ?? false);

            $state = [
                'namespace_fallback_count' => $namespaceFallback,
                'mapped_count' => $mapped,
                'observations_written' => $written,
                'unmapped_count' => $unmapped,
                'source_count' => count($batch),
                'staged_count' => count($batch),
                'native_stock_applied' => $nativeStockApplied,
                'last_success' => $now->toIso8601String(),
                'native_stock_authority' => $nativeStockAuthority,
            ];
            app(ArkanConvergence::class)->save('current.stock', $state);
            app(ArkanReconciliationService::class)->invalidateCache('production');

            return $state;
        } catch (\Throwable $e) {
            app(ArkanConvergence::class)->failure('current.stock', $e);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
