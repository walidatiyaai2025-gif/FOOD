<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverAssignment;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a driver delivery adjustment for one in-progress order: delivered
 * quantities (partial delivery supported) and the final unit price for this
 * order only. Original ordered quantity / unit price stay on order_items,
 * the master product price is never touched, order totals/tax are recalculated
 * and an already-issued invoice is voided + reissued so the customer invoice
 * and the expected collection reflect what was actually delivered.
 */
final class DriverDeliveryAdjustmentService
{
    /** Assignment states in which the delivery is still in progress. */
    private const ACTIVE_ASSIGNMENT_STATUSES = ['assigned', 'accepted', 'picked_up', 'out_for_delivery'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly InvoiceService $invoices,
        private readonly DeliverySettlementService $settlements,
    ) {}

    /**
     * @param  list<array{order_item_id:int, delivered_quantity:float|int|string, final_unit_price?:float|int|string|null}>  $lines
     * @return array<string, mixed>
     */
    public function adjust(
        Order $order,
        Driver $driver,
        string $channel,
        User $actor,
        array $lines,
        string $reason,
        Request $request,
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required for a delivery adjustment.'],
            ]);
        }

        return DB::transaction(function () use ($order, $driver, $channel, $actor, $lines, $reason, $request): array {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            abort_unless(
                (int) $locked->store_id === (int) $driver->store_id
                    && strtolower((string) $locked->channel) === $channel,
                404,
            );
            abort_if(
                in_array(strtolower((string) $locked->status), ['delivered', 'completed', 'cancelled', 'failed'], true),
                409,
                'Delivery adjustments are not allowed after the order is completed.',
            );

            $assignment = DriverAssignment::query()
                ->where('order_id', $locked->getKey())
                ->where('driver_id', $driver->getKey())
                ->where('assignment_type', $channel)
                ->where('store_id', (int) $driver->store_id)
                ->whereIn('status', self::ACTIVE_ASSIGNMENT_STATUSES)
                ->whereNull('completed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();
            abort_unless(
                $assignment instanceof DriverAssignment,
                403,
                'Only the assigned driver may adjust this delivery.',
            );

            $items = OrderItem::query()
                ->where('order_id', $locked->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (OrderItem $item): int => (int) $item->getKey());
            abort_if($items->isEmpty(), 409, 'Order has no items to adjust.');

            $before = [
                'subtotal' => round((float) $locked->subtotal, 3),
                'discount_total' => round((float) $locked->discount_total, 3),
                'tax_total' => round((float) ($locked->tax_total ?? 0), 3),
                'grand_total' => round((float) $locked->grand_total, 3),
                'items' => $items->map(static fn (OrderItem $item): array => [
                    'order_item_id' => (int) $item->getKey(),
                    'quantity' => round((float) $item->quantity, 3),
                    'unit_price' => round((float) $item->unit_price, 3),
                    'delivered_quantity' => $item->delivered_quantity === null
                        ? null
                        : round((float) $item->delivered_quantity, 3),
                    'final_unit_price' => $item->final_unit_price === null
                        ? null
                        : round((float) $item->final_unit_price, 3),
                ])->values()->all(),
            ];

            $seen = [];
            foreach ($lines as $index => $line) {
                $itemId = (int) ($line['order_item_id'] ?? 0);
                $item = $items->get($itemId);
                if (! $item instanceof OrderItem || isset($seen[$itemId])) {
                    throw ValidationException::withMessages([
                        "items.{$index}.order_item_id" => ['Item does not belong to this order or is duplicated.'],
                    ]);
                }
                $seen[$itemId] = true;

                $delivered = round((float) $line['delivered_quantity'], 3);
                if ($delivered < 0 || $delivered > round((float) $item->quantity, 3) + 0.0005) {
                    throw ValidationException::withMessages([
                        "items.{$index}.delivered_quantity" => [
                            'Delivered quantity must be between 0 and the ordered quantity.',
                        ],
                    ]);
                }

                $finalPrice = array_key_exists('final_unit_price', $line) && $line['final_unit_price'] !== null
                    ? round((float) $line['final_unit_price'], 3)
                    : round((float) ($item->final_unit_price ?? $item->unit_price), 3);
                if ($finalPrice < 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.final_unit_price" => ['Final unit price cannot be negative.'],
                    ]);
                }

                $item->forceFill([
                    'delivered_quantity' => $delivered,
                    'final_unit_price' => $finalPrice,
                ])->save();
            }

            // Unlisted lines keep their previous adjustment, or count as fully
            // delivered at the original price on the first adjustment.
            $newSubtotal = 0.0;
            $partial = false;
            $totalDelivered = 0.0;
            foreach ($items as $item) {
                $delivered = $item->delivered_quantity === null
                    ? round((float) $item->quantity, 3)
                    : round((float) $item->delivered_quantity, 3);
                $finalPrice = $item->final_unit_price === null
                    ? round((float) $item->unit_price, 3)
                    : round((float) $item->final_unit_price, 3);
                $newSubtotal += round($delivered * $finalPrice, 3);
                $totalDelivered += $delivered;
                if ($delivered + 0.0005 < round((float) $item->quantity, 3)) {
                    $partial = true;
                }
            }
            if ($totalDelivered <= 0.0005) {
                throw ValidationException::withMessages([
                    'items' => ['At least one item must be delivered; use failed delivery otherwise.'],
                ]);
            }
            $newSubtotal = round($newSubtotal, 3);

            // Scale header discount/tax with the delivered subtotal so a
            // partial delivery does not keep the full-order discount or tax.
            $oldSubtotal = $before['subtotal'];
            $ratio = $oldSubtotal > 0.0005 ? $newSubtotal / $oldSubtotal : 0.0;
            $newDiscount = round(min($before['discount_total'] * $ratio, $newSubtotal), 3);
            $newTax = round($before['tax_total'] * $ratio, 3);
            // Delta form preserves any other grand-total components (delivery).
            $newGrandTotal = round(max(
                $before['grand_total']
                    + ($newSubtotal - $oldSubtotal)
                    - ($newDiscount - $before['discount_total'])
                    + ($newTax - $before['tax_total']),
                0,
            ), 3);

            // Authorized, audited exception to the commercial-snapshot lock:
            // originals are preserved on the items + pre_adjustment_grand_total.
            $locked->forceFill([
                'subtotal' => $newSubtotal,
                'discount_total' => $newDiscount,
                'tax_total' => $newTax,
                'grand_total' => $newGrandTotal,
                'partial_delivery' => $partial,
                'pre_adjustment_grand_total' => $locked->pre_adjustment_grand_total
                    ?? $before['grand_total'],
                'delivery_adjustment_reason' => $reason,
                'delivery_adjusted_by_user_id' => $actor->getKey(),
                'delivery_adjusted_at' => now(),
            ])->saveQuietly();

            // Keep the customer invoice truthful: void + reissue at the
            // adjusted totals/lines (payments are re-linked by InvoiceService).
            $invoice = Invoice::query()
                ->where('order_id', $locked->getKey())
                ->whereIn('status', ['issued', 'reissued'])
                ->orderByDesc('revision')
                ->orderByDesc('id')
                ->first();
            if ($invoice instanceof Invoice) {
                $invoice = $this->invoices->voidAndReissue(
                    $invoice,
                    $actor,
                    'Driver delivery adjustment: '.$reason,
                );
            }

            $fresh = $locked->fresh();
            $payment = DB::table('payments')
                ->where('order_id', $fresh->getKey())
                ->orderByDesc('id')
                ->first(['provider', 'status', 'amount', 'currency', 'metadata']);
            $settlement = $this->settlements->summarize($fresh, $invoice, $payment);
            $expectedCollection = round((float) $settlement['amount_to_collect_now'], 3);
            $fresh->forceFill(['expected_collection_amount' => $expectedCollection])->saveQuietly();

            $after = [
                'subtotal' => $newSubtotal,
                'discount_total' => $newDiscount,
                'tax_total' => $newTax,
                'grand_total' => $newGrandTotal,
                'partial_delivery' => $partial,
                'expected_collection_amount' => $expectedCollection,
                'invoice_id' => $invoice?->getKey(),
                'invoice_number' => $invoice?->invoice_number,
                'reason' => $reason,
                'items' => $items->map(static fn (OrderItem $item): array => [
                    'order_item_id' => (int) $item->getKey(),
                    'quantity' => round((float) $item->quantity, 3),
                    'unit_price' => round((float) $item->unit_price, 3),
                    'delivered_quantity' => $item->delivered_quantity === null
                        ? round((float) $item->quantity, 3)
                        : round((float) $item->delivered_quantity, 3),
                    'final_unit_price' => $item->final_unit_price === null
                        ? round((float) $item->unit_price, 3)
                        : round((float) $item->final_unit_price, 3),
                ])->values()->all(),
            ];

            $this->audit->record(
                'delivery.order.adjusted',
                $actor,
                $fresh,
                $before,
                $after,
                $request,
            );

            return [
                'order_id' => (int) $fresh->getKey(),
                'assignment_id' => (int) $assignment->getKey(),
                'status' => (string) $fresh->status,
                'currency' => (string) $fresh->currency,
                'partial_delivery' => $partial,
                'subtotal' => $newSubtotal,
                'discount_total' => $newDiscount,
                'delivery_total' => round((float) $fresh->delivery_total, 3),
                'tax_total' => $newTax,
                'grand_total' => $newGrandTotal,
                'pre_adjustment_grand_total' => round((float) $fresh->pre_adjustment_grand_total, 3),
                'expected_collection_amount' => $expectedCollection,
                'settlement' => $settlement,
                'invoice' => $invoice === null ? null : [
                    'id' => (int) $invoice->getKey(),
                    'invoice_number' => (string) $invoice->invoice_number,
                    'revision' => (int) ($invoice->revision ?? 1),
                    'status' => (string) $invoice->status,
                    'total' => round((float) $invoice->total, 3),
                ],
                'items' => $after['items'],
                'reason' => $reason,
                'adjusted_by_user_id' => (int) $actor->getKey(),
                'adjusted_at' => $fresh->delivery_adjusted_at === null
                    ? null
                    : (string) $fresh->delivery_adjusted_at,
            ];
        }, 3);
    }
}
