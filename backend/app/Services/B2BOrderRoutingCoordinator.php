<?php

namespace App\Services;

use App\Models\DriverAssignment;
use App\Models\Order;
use App\Models\OrderDispatchState;
use App\Models\OrderVanAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class B2BOrderRoutingCoordinator
{
    private const TERMINAL_DRIVER_STATUSES = ['unassigned', 'reassigned', 'cancelled', 'canceled', 'completed', 'delivered', 'failed'];

    public function __construct(
        private readonly OrderTerritoryRoutingService $routing,
    ) {}

    public function routeCreatedOrder(
        Order $order,
        ?User $actor,
        string $source,
    ): ?OrderDispatchState {
        $order->refresh();

        if (strtolower(trim((string) $order->channel)) !== 'b2b') {
            return null;
        }

        $source = strtolower(trim($source));
        if ($source === '') {
            $source = 'unknown';
        }

        $current = OrderDispatchState::query()
            ->where('order_id', $order->getKey())
            ->first();

        if (
            $current instanceof OrderDispatchState
            && (string) $current->status === 'assigned'
            && (string) $current->current_assignee_type === 'van'
            && $current->current_assignee_id !== null
        ) {
            return $current;
        }

        // Arkan representative assignment is the primary B2B routing source.
        // Van routing remains the fallback when no eligible representative driver exists.
        $driverState = $this->routeToResponsibleDriver($order, $source);
        if ($driverState instanceof OrderDispatchState) {
            return $driverState;
        }

        try {
            return $this->routing->route($order, $actor);
        } catch (Throwable $exception) {
            report($exception);

            try {
                return $this->routing->deferToDispatch(
                    $order,
                    $actor,
                    'post_create_guard',
                    'routing_exception',
                    [
                        'post_create_source' => $source,
                        'exception_class' => $exception::class,
                    ],
                );
            } catch (Throwable $deferException) {
                report($deferException);

                return null;
            }
        }
    }

    private function routeToResponsibleDriver(Order $order, string $source): ?OrderDispatchState
    {
        if (
            (int) ($order->b2b_customer_id ?? 0) <= 0
            || ! Schema::hasTable('arkan_rep_assignment_events')
            || ! Schema::hasTable('arkan_sales_representatives')
            || ! Schema::hasTable('legacy_import_mappings')
        ) {
            return null;
        }

        $driver = DB::table('arkan_rep_assignment_events as e')
            ->join('arkan_sales_representatives as r', 'r.id', '=', 'e.representative_id')
            ->join('legacy_import_mappings as m', function ($join): void {
                $join->on('m.source_key', '=', 'r.source_key')
                    ->where('m.source_system', 'foodex_sqlserver')
                    ->where('m.source_table', 'wh_SalesReps')
                    ->where('m.target_table', 'drivers');
            })
            ->join('drivers as d', 'd.id', '=', 'm.target_id')
            ->where('e.b2b_customer_id', (int) $order->b2b_customer_id)
            ->where('d.store_id', (int) $order->store_id)
            ->where('d.driver_type', 'b2b')
            ->where('d.is_active', true)
            ->where('d.is_available', true)
            ->orderByDesc('e.sequence')
            ->orderByDesc('e.id')
            ->first(['d.id as driver_id']);

        if ($driver === null) {
            return null;
        }

        return DB::transaction(function () use ($order, $source, $driver): ?OrderDispatchState {
            // Serialize concurrent routing of the same order so only one actor is assigned.
            Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

            // Never create a Driver assignment while a Van already holds the order.
            $vanActive = OrderVanAssignment::query()
                ->where('order_id', $order->getKey())
                ->where('status', 'active')
                ->exists();
            if ($vanActive) {
                return null;
            }

            $active = DriverAssignment::query()
                ->where('order_id', $order->getKey())
                ->where('assignment_type', 'b2b')
                ->whereNotIn('status', self::TERMINAL_DRIVER_STATUSES)
                ->first();

            if ($active !== null) {
                return OrderDispatchState::query()->firstOrCreate(
                    ['order_id' => (int) $order->getKey()],
                    [
                        'status' => 'assigned',
                        'routing_source' => 'arkan_representative',
                        'routing_reason' => 'responsible_driver_first',
                        'current_assignee_type' => 'driver',
                        'current_assignee_id' => (int) $active->driver_id,
                        'decision_key' => hash('sha256', 'existing-driver|'.$order->getKey().'|'.$active->driver_id),
                        'decided_at' => now(),
                    ],
                );
            }

            DriverAssignment::query()->create([
                'driver_id' => (int) $driver->driver_id,
                'order_id' => (int) $order->getKey(),
                'store_id' => (int) $order->store_id,
                'assignment_type' => 'b2b',
                'status' => 'assigned',
                'assigned_at' => now(),
            ]);

            return OrderDispatchState::query()->updateOrCreate(
                ['order_id' => (int) $order->getKey()],
                [
                    'status' => 'assigned',
                    'routing_source' => 'arkan_representative',
                    'routing_reason' => 'responsible_driver_first',
                    'current_assignee_type' => 'driver',
                    'current_assignee_id' => (int) $driver->driver_id,
                    'decision_key' => hash('sha256', implode('|', [
                        'arkan_representative',
                        $order->getKey(),
                        $driver->driver_id,
                        $source,
                    ])),
                    'decided_at' => now(),
                ],
            );
        }, 3);
    }
}
