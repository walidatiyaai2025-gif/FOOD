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
        return isset($this->historicalImportedIds([$order])[(int) $order->getKey()]);
    }

    /** @param list<Order> $orders
     * @return array<int, bool>
     */
    public function historicalImportedIds(array $orders): array
    {
        $historical = [];
        $candidates = [];
        foreach ($orders as $order) {
            $decision = $this->snapshotDecision($order);
            $id = (int) $order->getKey();
            if ($decision === true) {
                $historical[$id] = true;
            } elseif ($decision === null) {
                $candidates[] = $id;
            }
        }

        if ($candidates === []) {
            return $historical;
        }

        if (Schema::hasTable('order_status_history')) {
            foreach (DB::table('order_status_history')->whereIn('order_id', $candidates)
                ->where('note', 'legacy_foodex_import')->pluck('order_id') as $id) {
                $historical[(int) $id] = true;
            }
        }

        foreach (['legacy_import_mappings', 'arkan_import_links'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', 'wh_TransHeader')
                ->where('target_table', 'orders')
                ->whereIn('target_id', $candidates)->pluck('target_id') as $id) {
                $historical[(int) $id] = true;
            }
        }

        return $historical;
    }

    private function snapshotDecision(Order $order): ?bool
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

        return null;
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
