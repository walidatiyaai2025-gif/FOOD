<?php

namespace App\Services\Arkan;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A durable intent, deliberately NOT an Arkan writer. */
final class ArkanOrderOutbox
{
    public function capture(Order $order): void
    {
        if ($order->channel !== 'b2b'
            || app(ArkanOrderDispatchGuard::class)->isAnyImported($order)
            || ! app(ArkanOperationalAccess::class)->canRead()) {
            return;
        }

        // With the master OFF, a normal FOODEX checkout must remain unchanged.
        if (! app(ArkanIntegrationSettings::class)->snapshot()['enabled']
            && ! (app()->environment('local') && (app(ArkanConvergence::class)->state('operational.control')['enabled'] ?? false))) {
            return;
        }

        DB::table('arkan_order_outbox')->insertOrIgnore([
            'order_id' => $order->getKey(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'blocked',
            'reason' => 'writer_not_approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
