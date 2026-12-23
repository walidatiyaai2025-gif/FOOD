<?php

namespace App\Services\Arkan;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Prevents historical imported orders/invoices (e.g. Arkan TransType 3/19
 * or legacy batch imports) from entering live delivery dispatch, while keeping
 * native orders and active Arkan TransType 50 sales orders dispatchable.
 */
final class ArkanOrderDispatchGuard
{
    public function isHistoricalImported(Order $order): bool
    {
        $rawSnapshot = $order->pricing_snapshot;
        $snapshot = is_array($rawSnapshot) ? $rawSnapshot : [];

        $sourceSystem = (string) ($snapshot['source_system'] ?? '');
        $transType = isset($snapshot['source_trans_type']) ? (int) $snapshot['source_trans_type'] : null;

        if ($transType === 50 || str_starts_with((string) $order->order_number, 'FDX-ORDER-50-')) {
            return false;
        }

        if ($sourceSystem === ArkanAdditiveMaterializer::SOURCE_SYSTEM) {
            return true;
        }

        if (str_starts_with((string) $order->order_number, 'FDX-ORDER-')) {
            return true;
        }

        if (Schema::hasTable('order_status_history')
            && DB::table('order_status_history')
                ->where('order_id', $order->getKey())
                ->where('note', 'legacy_foodex_import')
                ->exists()) {
            return true;
        }

        foreach (['legacy_import_mappings', 'arkan_import_links'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (DB::table($table)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', 'wh_TransHeader')
                ->where('target_table', 'orders')
                ->where('target_id', $order->getKey())
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    public function isAnyImported(Order $order): bool
    {
        if (str_starts_with((string) $order->order_number, 'FDX-ORDER-')) {
            return true;
        }

        return $this->isHistoricalImported($order);
    }

    public function assertDispatchable(Order $order): void
    {
        if ($this->isHistoricalImported($order)) {
            throw new HttpException(
                409,
                'Historical imported Arkan orders/invoices cannot be dispatched to drivers or vans.',
            );
        }
    }
}
