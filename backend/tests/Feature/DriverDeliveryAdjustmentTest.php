<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\DriverAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\User;
use App\Services\InvoiceService;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverDeliveryAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_driver_adjusts_partial_delivery_and_invoice_is_reissued(): void
    {
        [$order, $itemA, $itemB, $driverUser, $customerUser, $storeProductId] = $this->fixture();
        $invoice = app(InvoiceService::class)->issueForOrder($order, $driverUser);
        $this->assertSame(104.0, (float) $invoice->total);

        Sanctum::actingAs($driverUser, ['app:driver']);
        $response = $this->postJson("/api/v1/driver/orders/{$order->id}/delivery-adjustment", [
            'reason' => 'Customer accepted 2 of 4 and agreed a lower price',
            'items' => [
                ['order_item_id' => $itemA->id, 'delivered_quantity' => 2, 'final_unit_price' => 9],
                ['order_item_id' => $itemB->id, 'delivered_quantity' => 3, 'final_unit_price' => 20],
            ],
        ])->assertOk()
            ->assertJsonPath('data.partial_delivery', true)
            ->assertJsonPath('data.subtotal', 78)
            ->assertJsonPath('data.discount_total', 7.8)
            ->assertJsonPath('data.tax_total', 7.02)
            ->assertJsonPath('data.grand_total', 82.22)
            ->assertJsonPath('data.pre_adjustment_grand_total', 104)
            ->assertJsonPath('data.expected_collection_amount', 82.22)
            ->assertJsonPath('data.invoice.revision', 2);

        // Originals preserved; master (store) price untouched.
        $this->assertDatabaseHas('order_items', [
            'id' => $itemA->id, 'quantity' => 4, 'unit_price' => 10,
            'delivered_quantity' => 2, 'final_unit_price' => 9,
        ]);
        $this->assertSame(10.0, (float) DB::table('store_products')->where('id', $storeProductId)->value('price'));
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'grand_total' => 82.22, 'partial_delivery' => 1,
            'expected_collection_amount' => 82.22,
            'delivery_adjusted_by_user_id' => $driverUser->id,
        ]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'voided']);
        $reissuedId = (int) $response->json('data.invoice.id');
        $this->assertDatabaseHas('invoices', ['id' => $reissuedId, 'status' => 'reissued', 'total' => 82.22]);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $reissuedId, 'quantity' => 2, 'unit_price' => 9, 'line_total' => 18,
        ]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'delivery.order.adjusted', 'user_id' => $driverUser->id]);

        // Customer sees the reissued invoice automatically with canonical status + PDF.
        Sanctum::actingAs($customerUser);
        $this->getJson('/api/v1/invoices?status=open')
            ->assertOk()
            ->assertJsonPath('data.0.id', $reissuedId)
            ->assertJsonPath('data.0.visibility_status', 'open')
            ->assertJsonPath('data.0.outstanding_amount', 82.22)
            ->assertJsonPath('data.0.pdf_path', "/api/v1/invoices/{$reissuedId}/download");
        $this->get("/api/v1/invoices/{$reissuedId}/download")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Partial payment -> partial; Arkan outbox blocked -> pending_arkan_approval.
        DB::table('payments')->insert([
            'order_id' => $order->id, 'invoice_id' => $reissuedId,
            'provider' => 'cash_on_delivery', 'status' => 'paid',
            'amount' => 10, 'currency' => 'EGP',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson("/api/v1/invoices/{$reissuedId}")
            ->assertOk()
            ->assertJsonPath('data.visibility_status', 'partial')
            ->assertJsonPath('data.paid_amount', 10);

        DB::table('arkan_order_outbox')->insert([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'blocked', 'reason' => 'writer_not_approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson('/api/v1/invoices?status=pending_arkan_approval')
            ->assertOk()
            ->assertJsonPath('data.0.visibility_status', 'pending_arkan_approval');
        $this->getJson('/api/v1/invoices?status=cancelled')
            ->assertOk()
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.visibility_status', 'cancelled');
    }

    public function test_only_assigned_driver_and_only_before_completion(): void
    {
        [$order, $itemA, , $driverUser] = $this->fixture();
        app(InvoiceService::class)->issueForOrder($order, $driverUser);
        $payload = [
            'reason' => 'Partial delivery at the door',
            'items' => [['order_item_id' => $itemA->id, 'delivered_quantity' => 1, 'final_unit_price' => 10]],
        ];

        $otherDriverUser = $this->driverUser((int) $order->store_id, 'other-driver@example.test');
        Sanctum::actingAs($otherDriverUser, ['app:driver']);
        $this->postJson("/api/v1/driver/orders/{$order->id}/delivery-adjustment", $payload)
            ->assertForbidden();

        Sanctum::actingAs($driverUser, ['app:driver']);
        $this->postJson("/api/v1/driver/orders/{$order->id}/delivery-adjustment", [
            'items' => $payload['items'],
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/driver/orders/{$order->id}/delivery-adjustment", [
            'reason' => 'Too many delivered',
            'items' => [['order_item_id' => $itemA->id, 'delivered_quantity' => 99]],
        ])->assertUnprocessable();

        DB::table('orders')->where('id', $order->id)->update(['status' => 'delivered']);
        DB::table('driver_assignments')->where('order_id', $order->id)
            ->update(['status' => 'delivered', 'completed_at' => now()]);
        $this->postJson("/api/v1/driver/orders/{$order->id}/delivery-adjustment", $payload)
            ->assertConflict();
    }

    /** @return array{0: Order, 1: OrderItem, 2: OrderItem, 3: User, 4: User, 5: int} */
    private function fixture(): array
    {
        $this->seed(CoreReferenceSeeder::class);
        $typeId = (int) DB::table('store_types')->where('code', 'B2C')->value('id');
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $typeId, 'code' => 'ADJ-B2C', 'name' => 'Adjustment Store',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ADJ-EA', 'name' => 'Each', 'decimal_places' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $makeProduct = function (string $sku, float $price) use ($unitId, $storeId): array {
            $productId = (int) DB::table('products')->insertGetId([
                'unit_id' => $unitId, 'sku' => $sku, 'name' => $sku,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $storeProductId = (int) DB::table('store_products')->insertGetId([
                'store_id' => $storeId, 'product_id' => $productId, 'price' => $price,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$productId, $storeProductId];
        };
        [$productA, $storeProductA] = $makeProduct('ADJ-A', 10);
        [$productB] = $makeProduct('ADJ-B', 20);

        $customerUser = User::query()->create([
            'name' => 'Customer', 'email' => 'adjustment-customer@example.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'user_id' => $customerUser->id, 'type' => 'b2c',
            'name' => 'Customer', 'email' => $customerUser->email,
        ]);
        $order = Order::query()->create([
            'store_id' => $storeId, 'customer_id' => $customer->id,
            'order_number' => 'ADJ-1', 'channel' => 'b2c', 'status' => 'out_for_delivery',
            'currency' => 'EGP', 'subtotal' => 100, 'discount_total' => 10,
            'delivery_total' => 5, 'tax_total' => 9, 'grand_total' => 104,
            'payment_method' => 'cash_on_delivery',
        ]);
        $itemA = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => $productA,
            'sku_snapshot' => 'ADJ-A', 'name_snapshot' => 'ADJ-A',
            'quantity' => 4, 'unit_price' => 10, 'line_total' => 40, 'currency' => 'EGP',
        ]);
        $itemB = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => $productB,
            'sku_snapshot' => 'ADJ-B', 'name_snapshot' => 'ADJ-B',
            'quantity' => 3, 'unit_price' => 20, 'line_total' => 60, 'currency' => 'EGP',
        ]);
        DB::table('payments')->insert([
            'order_id' => $order->id, 'invoice_id' => null,
            'provider' => 'cash_on_delivery', 'status' => 'pending',
            'amount' => 104, 'currency' => 'EGP',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $driverUser = $this->driverUser($storeId, 'adjustment-driver@example.test');
        $driver = Driver::query()->where('user_id', $driverUser->id)->firstOrFail();
        DriverAssignment::query()->create([
            'driver_id' => $driver->id, 'order_id' => $order->id, 'store_id' => $storeId,
            'assignment_type' => 'b2c', 'status' => 'out_for_delivery', 'assigned_at' => now(),
        ]);

        return [$order, $itemA, $itemB, $driverUser, $customerUser, $storeProductA];
    }

    private function driverUser(int $storeId, string $email): User
    {
        $user = User::query()->create([
            'name' => 'Driver', 'email' => $email,
            'password' => 'password', 'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', 'B2C_DRIVER')->firstOrFail());
        Driver::query()->create([
            'user_id' => $user->id, 'store_id' => $storeId, 'driver_type' => 'b2c',
            'is_available' => true, 'is_active' => true,
        ]);

        return $user;
    }
}
