<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Immutable shadow inventory observations. Native inventories/stock movements are untouched.
 * A validated Arkan warehouse/quantity source mapping must be certified before writing here
 * from actual source data. Importing wh_ItemStockOnHand as current without proof is forbidden.
 */
final class ArkanStockObservations
{
    public function __construct(private readonly ArkanStockAvailability $availability) {}

    public function append(
        int $productId,
        string $sourceItemKey,
        string $warehouseKey,
        string $quantity,
        CarbonImmutable $observedAt,
    ): bool {
        if ($productId < 1 || ! preg_match('/^[1-9][0-9]*$/D', $sourceItemKey)
            || trim($warehouseKey) === '' || mb_strlen($warehouseKey) > 190
            || ! is_numeric($quantity) || ! is_finite((float) $quantity)
            || $observedAt->greaterThan(CarbonImmutable::now()->addSeconds(30))) {
            throw new InvalidArgumentException('Invalid Arkan stock observation.');
        }

        return DB::transaction(function () use (
            $productId, $sourceItemKey, $warehouseKey, $quantity, $observedAt
        ): bool {
            $last = DB::table('arkan_stock_observations')
                ->where('source_item_key', $sourceItemKey)
                ->where('source_warehouse_key', $warehouseKey)
                ->orderByDesc('id')->lockForUpdate()
                ->first(['sequence', 'source_quantity', 'observed_at']);

            $normalized = number_format((float) $quantity, 3, '.', '');
            if ($last !== null) {
                $previousAt = CarbonImmutable::parse($last->observed_at);
                // A delayed snapshot must never replace newer stock truth.
                if ($observedAt->lessThan($previousAt)) {
                    return false;
                }

                // Repeated identical polls are deduplicated, but an unchanged source
                // needs a fresh immutable observation before the 5-minute TTL expires.
                $unchanged = number_format((float) $last->source_quantity, 3, '.', '') === $normalized;
                if ($unchanged && $previousAt->diffInSeconds($observedAt) < 240) {
                    return false;
                }
            }

            DB::table('arkan_stock_observations')->insert([
                'product_id' => $productId,
                'source_item_key' => $sourceItemKey,
                'source_warehouse_key' => $warehouseKey,
                'source_quantity' => $normalized,
                'sequence' => $last === null ? 1 : (int) $last->sequence + 1,
                'observed_at' => $observedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        }, 3);
    }

    /**
     * Append a validated canonical snapshot atomically. Uniqueness is defined
     * by source item/location, never by a mutable native product identity.
     *
     * @param  list<array{product_id:int,source_item_key:string,source_warehouse_key:string,source_quantity:string}>  $rows
     */
    public function appendSnapshot(array $rows, CarbonImmutable $observedAt): int
    {
        $keys = [];
        foreach ($rows as $row) {
            $key = $row['source_item_key'].'|'.$row['source_warehouse_key'];
            if (isset($keys[$key]) || $row['product_id'] < 1
                || ! preg_match('/^[1-9][0-9]*$/D', $row['source_item_key'])
                || trim($row['source_warehouse_key']) === '' || mb_strlen($row['source_warehouse_key']) > 190
                || ! is_numeric($row['source_quantity']) || ! is_finite((float) $row['source_quantity'])
                || abs((float) $row['source_quantity']) >= 100000000000
                || $observedAt->greaterThan(CarbonImmutable::now()->addSeconds(30))) {
                throw new InvalidArgumentException('Invalid or duplicate Arkan stock snapshot identity.');
            }
            $keys[$key] = $row;
        }

        return DB::transaction(function () use ($keys, $observedAt): int {
            $latest = [];
            foreach (array_chunk(array_values(array_unique(array_column($keys, 'source_item_key'))), 250) as $items) {
                $ids = DB::table('arkan_stock_observations')->whereIn('source_item_key', $items)
                    ->selectRaw('MAX(id) AS id')->groupBy('source_item_key', 'source_warehouse_key')->pluck('id');
                foreach (array_chunk($ids->all(), 500) as $chunk) {
                    foreach (DB::table('arkan_stock_observations')->whereIn('id', $chunk)->lockForUpdate()->get() as $row) {
                        $latest[$row->source_item_key.'|'.$row->source_warehouse_key] = $row;
                    }
                }
            }

            $insert = [];
            foreach ($keys as $key => $row) {
                $previous = $latest[$key] ?? null;
                $quantity = number_format((float) $row['source_quantity'], 3, '.', '');
                if ($previous !== null) {
                    if ((int) $previous->product_id !== $row['product_id']) {
                        throw new InvalidArgumentException('Arkan stock identity was relinked.');
                    }
                    $previousAt = CarbonImmutable::parse($previous->observed_at);
                    if ($observedAt->lessThan($previousAt)) {
                        throw new InvalidArgumentException('Arkan stock snapshot is older than stored observation.');
                    }
                    if ($quantity === number_format((float) $previous->source_quantity, 3, '.', '')
                        && $previousAt->diffInSeconds($observedAt) < 240) {
                        continue;
                    }
                }

                $insert[] = array_replace($row, [
                    'source_quantity' => $quantity,
                    'sequence' => $previous === null ? 1 : (int) $previous->sequence + 1,
                    'observed_at' => $observedAt,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            foreach (array_chunk($insert, 300) as $batch) {
                DB::table('arkan_stock_observations')->insert($batch);
            }

            return count($insert);
        }, 3);
    }

    /**
     * @return array{saleable:string,allocated:string,stale:bool}
     */
    public function currentAllocation(
        string $sourceItemKey,
        string $warehouseKey,
        int $percent,
        string $notYetReflectedReservations,
        string $unitIncrement = '1',
        int $maxAgeSeconds = 300,
        ?int $expectedProductId = null,
    ): array {
        $query = DB::table('arkan_stock_observations')
            ->where('source_item_key', $sourceItemKey)
            ->where('source_warehouse_key', $warehouseKey);
        // The approved product link must also match the stock observation.
        // A stale/relinked source key cannot expose another product's quantity.
        if ($expectedProductId !== null) {
            $query->where('product_id', $expectedProductId);
        }
        $latest = $query->orderByDesc('id')->first(['source_quantity', 'observed_at']);

        if ($latest === null) {
            return ['saleable' => '0.000', 'allocated' => '0.000', 'stale' => true];
        }

        return $this->availability->calculate(
            (string) $latest->source_quantity,
            $percent,
            $notYetReflectedReservations,
            $unitIncrement,
            CarbonImmutable::parse($latest->observed_at),
            $maxAgeSeconds,
        );
    }
}
