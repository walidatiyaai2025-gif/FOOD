<?php

namespace App\Services;

use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Arkan\ArkanStockAuthority;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class OrderInventoryReservationService
{
    /**
     * @param  list<array{product_id: int, quantity: float}>  $items
     */
    public function reserve(Order $order, User $user, array $items, string $reason = 'dashboard_order'): void
    {
        foreach ($items as $item) {
            $inventoryQuery = DB::table('inventories')
                ->select('inventories.id', 'inventories.quantity', 'inventories.reserved_quantity')
                ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
                ->where('warehouses.store_id', (int) $order->store_id)
                ->where('warehouses.is_active', true)
                ->where('inventories.product_id', $item['product_id']);

            if (strtolower((string) $order->channel) === 'b2b') {
                if ($order->warehouse_id === null) {
                    throw new HttpException(409, 'A Wholesale warehouse is required for this order.');
                }
                $inventoryQuery->where('warehouses.id', (int) $order->warehouse_id);
            }

            $inventoryRows = $inventoryQuery
                ->orderBy('inventories.id')
                ->lockForUpdate()
                ->get();

            if ($inventoryRows->isEmpty()) {
                if (strtolower((string) $order->channel) === 'b2b') {
                    throw new HttpException(409, 'A selected product is not stocked in the selected Wholesale warehouse.');
                }

                // Retail checkout keeps its existing non-stock-managed product behavior.
                continue;
            }

            $available = (float) $inventoryRows->sum(
                static fn (object $row): float => max(
                    0.0,
                    (float) $row->quantity - (float) $row->reserved_quantity,
                ),
            );

            if (strtolower((string) $order->channel) === 'b2b') {
                $arkanAvailable = app(ArkanStockAuthority::class)->availableForWarehouse(
                    (int) $item['product_id'],
                    (int) $order->warehouse_id,
                    $available,
                    (float) $inventoryRows->sum(
                        static fn (object $row): float => (float) $row->reserved_quantity,
                    ),
                );
                if ($arkanAvailable !== null) {
                    $available = min($available, $arkanAvailable);
                }
            }

            if ($item['quantity'] > $available) {
                throw new HttpException(409, 'A selected product does not have enough stock.');
            }

            $remaining = $item['quantity'];
            foreach ($inventoryRows as $inventoryRow) {
                $rowAvailable = max(
                    0.0,
                    (float) $inventoryRow->quantity - (float) $inventoryRow->reserved_quantity,
                );
                $reserve = min($remaining, $rowAvailable);

                if ($reserve > 0) {
                    DB::table('inventories')
                        ->where('id', $inventoryRow->id)
                        ->increment('reserved_quantity', $reserve);

                    StockMovement::query()->create([
                        'inventory_id' => (int) $inventoryRow->id,
                        'store_id' => (int) $order->store_id,
                        'user_id' => $user->getKey(),
                        'type' => 'reserve',
                        'quantity' => $reserve,
                        'reference_type' => 'order',
                        'reference_id' => $order->getKey(),
                        'reason' => $reason,
                    ]);

                    $remaining -= $reserve;
                }

                if ($remaining <= 0) {
                    break;
                }
            }
        }
    }

    public function release(Order $order, User $user, string $reason = 'order_cancelled'): void
    {
        foreach ($this->activeReservations($order) as $inventoryId => $quantity) {
            $inventory = DB::table('inventories')
                ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
                ->where('inventories.id', $inventoryId)
                ->where('warehouses.store_id', (int) $order->store_id)
                ->lockForUpdate()
                ->first(['inventories.*']);

            if ($inventory === null) {
                continue;
            }

            DB::table('inventories')
                ->where('id', $inventoryId)
                ->update([
                    'reserved_quantity' => max(0.0, (float) $inventory->reserved_quantity - $quantity),
                    'updated_at' => now(),
                ]);

            StockMovement::query()->create([
                'inventory_id' => $inventoryId,
                'store_id' => (int) $order->store_id,
                'user_id' => $user->getKey(),
                'type' => 'release',
                'quantity' => $quantity,
                'reference_type' => 'order',
                'reference_id' => $order->getKey(),
                'reason' => $reason,
            ]);
        }
    }

    public function consume(Order $order, User $user): void
    {
        // Wholesale stock remains reserved until Arkan confirms the posting and
        // the next stock sync reflects it.  Delivery is therefore an operational
        // event, not permission to decrement the local mirror.
        if ($this->holdsForArkanPosting($order)) {
            if (StockMovement::query()
                ->where('reference_type', 'order')
                ->where('reference_id', $order->getKey())
                ->where('type', 'sale_pending_arkan')
                ->exists()) {
                return;
            }

            foreach ($this->activeReservations($order) as $inventoryId => $quantity) {
                StockMovement::query()->create([
                    'inventory_id' => $inventoryId,
                    'store_id' => (int) $order->store_id,
                    'user_id' => $user->getKey(),
                    'type' => 'sale_pending_arkan',
                    'quantity' => -$quantity,
                    'reference_type' => 'order',
                    'reference_id' => $order->getKey(),
                    'reason' => 'order_delivered_pending_arkan_posting',
                ]);
            }

            return;
        }

        foreach ($this->activeReservations($order) as $inventoryId => $quantity) {
            $inventory = DB::table('inventories')
                ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
                ->where('inventories.id', $inventoryId)
                ->where('warehouses.store_id', (int) $order->store_id)
                ->lockForUpdate()
                ->first(['inventories.*']);

            if ($inventory === null) {
                throw new HttpException(409, 'Reserved inventory no longer exists.');
            }

            $onHand = (float) $inventory->quantity;
            $reserved = (float) $inventory->reserved_quantity;

            if ($quantity > $onHand || $quantity > $reserved) {
                throw new HttpException(409, 'Reserved inventory is inconsistent with the order.');
            }

            DB::table('inventories')
                ->where('id', $inventoryId)
                ->update([
                    'quantity' => $onHand - $quantity,
                    'reserved_quantity' => $reserved - $quantity,
                    'updated_at' => now(),
                ]);

            StockMovement::query()->create([
                'inventory_id' => $inventoryId,
                'store_id' => (int) $order->store_id,
                'user_id' => $user->getKey(),
                'type' => 'sale',
                'quantity' => -$quantity,
                'reference_type' => 'order',
                'reference_id' => $order->getKey(),
                'reason' => 'order_delivered',
            ]);
        }
    }

    /** Finalize a delivered B2B reservation after Arkan posting is confirmed. */
    public function finalizeArkanPosted(Order $order, User $user): void
    {
        abort_unless($this->holdsForArkanPosting($order), 409);

        $pending = StockMovement::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->where('type', 'sale_pending_arkan')
            ->get(['inventory_id', 'quantity']);

        foreach ($pending as $movement) {
            $quantity = abs((float) $movement->quantity);
            $inventory = DB::table('inventories')
                ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
                ->where('inventories.id', (int) $movement->inventory_id)
                ->where('warehouses.store_id', (int) $order->store_id)
                ->lockForUpdate()->first(['inventories.*']);
            if ($inventory === null || $quantity > (float) $inventory->quantity || $quantity > (float) $inventory->reserved_quantity) {
                throw new HttpException(409, 'Arkan-posted inventory is inconsistent with the order.');
            }

            DB::table('inventories')->where('id', $inventory->id)->update([
                'quantity' => (float) $inventory->quantity - $quantity,
                'reserved_quantity' => (float) $inventory->reserved_quantity - $quantity,
                'updated_at' => now(),
            ]);
            StockMovement::query()->create([
                'inventory_id' => (int) $movement->inventory_id,
                'store_id' => (int) $order->store_id,
                'user_id' => $user->getKey(),
                'type' => 'sale', 'quantity' => -$quantity,
                'reference_type' => 'order', 'reference_id' => $order->getKey(),
                'reason' => 'arkan_posted',
            ]);
        }
    }

    /** @return array<int, float> inventory_id => active reserved quantity */
    private function activeReservations(Order $order): array
    {
        $balances = [];

        $movements = StockMovement::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->where('store_id', (int) $order->store_id)
            ->whereIn('type', ['reserve', 'release', 'sale'])
            ->orderBy('id')
            ->get(['inventory_id', 'type', 'quantity']);

        foreach ($movements as $movement) {
            $inventoryId = (int) $movement->inventory_id;
            $balances[$inventoryId] ??= 0.0;
            $quantity = abs((float) $movement->quantity);

            if ($movement->type === 'reserve') {
                $balances[$inventoryId] += $quantity;
            } else {
                $balances[$inventoryId] -= $quantity;
            }
        }

        return collect($balances)
            ->map(static fn (float $quantity): float => round(max(0.0, $quantity), 3))
            ->filter(static fn (float $quantity): bool => $quantity > 0)
            ->all();
    }

    private function holdsForArkanPosting(Order $order): bool
    {
        if (strtolower((string) $order->channel) !== 'b2b' || ! $order->b2b_customer_id) {
            return false;
        }

        return DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('target_table', 'b2b_customers')
            ->where('target_id', (int) $order->b2b_customer_id)
            ->exists();
    }
}
