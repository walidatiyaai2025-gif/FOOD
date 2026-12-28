<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ArkanTransferAdminController;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ArkanTransferAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    private function makeSuperAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true, 'locale' => 'en']);
        $user->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        return $user;
    }

    /** @return array{order_id: int, outbox_id: int, b2b_customer_id: int} */
    private function seedOrderOutbox(): array
    {
        $storeTypeId = (int) DB::table('store_types')->where('code', 'B2B')->value('id');
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $storeTypeId, 'code' => 'AT-'.Str::random(6), 'name' => 'Transfer Store',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyId = (int) DB::table('customers')->insertGetId([
            'type' => 'b2b', 'name' => 'Transfer Customer', 'phone' => '+965 9999 8888',
            'email' => 'transfer@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $b2bId = (int) DB::table('b2b_customers')->insertGetId([
            'legacy_customer_id' => $legacyId, 'name' => 'Transfer Customer',
            'phone' => '99998888', 'email' => 'transfer@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderData = [
            'store_id' => $storeId, 'customer_id' => $legacyId, 'order_number' => 'AT-1001',
            'channel' => 'b2b', 'status' => 'delivered', 'currency' => 'KWD',
            'subtotal' => 10, 'discount_total' => 0, 'delivery_total' => 0, 'grand_total' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if (Schema::hasColumn('orders', 'b2b_customer_id')) {
            $orderData['b2b_customer_id'] = $b2bId;
        }
        $orderId = (int) DB::table('orders')->insertGetId($orderData);
        $outboxId = (int) DB::table('arkan_order_outbox')->insertGetId([
            'order_id' => $orderId, 'idempotency_key' => (string) Str::uuid(),
            'status' => 'blocked', 'reason' => 'writer_not_approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['order_id' => $orderId, 'outbox_id' => $outboxId, 'b2b_customer_id' => $b2bId];
    }

    public function test_pages_require_super_admin_and_render(): void
    {
        $urls = [
            '/admin/settings/arkan/order-transfer',
            '/admin/settings/arkan/customer-transfer',
            '/admin/settings/arkan/duplicate-phones',
            '/admin/settings/arkan/driver-assignments',
        ];
        foreach ($urls as $url) {
            $this->assertContains($this->get($url)->getStatusCode(), [302, 401, 403], $url);
        }
        $regular = User::factory()->create(['is_active' => true, 'locale' => 'en']);
        foreach ($urls as $url) {
            $this->actingAs($regular)->get($url)->assertStatus(403);
        }

        $this->seedOrderOutbox();
        $admin = $this->makeSuperAdmin();
        foreach ($urls as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
        $this->actingAs($admin)->get($urls[0])->assertSee('AT-1001')->assertSee('Transfer Customer');
        $this->actingAs($admin)->get($urls[1])->assertSee('Transfer Customer');
        // CSV export honours the same authorization and returns the row.
        $csv = $this->actingAs($admin)->get($urls[0].'?export=csv');
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('AT-1001', (string) $csv->getContent());
    }

    public function test_record_verified_document_is_idempotent(): void
    {
        ['outbox_id' => $outboxId] = $this->seedOrderOutbox();
        $admin = $this->makeSuperAdmin();
        $url = "/admin/settings/arkan/order-transfer/{$outboxId}/record-document";

        // Confirmation is mandatory.
        $this->actingAs($admin)->post($url, ['document_reference' => 'ARK-1'])
            ->assertSessionHasErrors('confirm');
        $this->assertDatabaseHas('arkan_order_outbox', ['id' => $outboxId, 'status' => 'blocked']);

        $this->actingAs($admin)->post($url, ['document_reference' => 'ARK-1', 'confirm' => '1'])
            ->assertRedirect(route('admin.arkan-transfer.orders'));
        $this->assertDatabaseHas('arkan_order_outbox', [
            'id' => $outboxId, 'status' => 'transferred', 'arkan_document_reference' => 'ARK-1',
        ]);

        // Second acknowledgement must not overwrite the verified reference.
        $this->actingAs($admin)->post($url, ['document_reference' => 'ARK-2', 'confirm' => '1'])
            ->assertRedirect(route('admin.arkan-transfer.orders'));
        $row = DB::table('arkan_order_outbox')->where('id', $outboxId)->first();
        $this->assertSame('ARK-1', $row->arkan_document_reference);
        $this->assertSame(1, (int) $row->attempts);
    }

    public function test_duplicate_phones_are_grouped_by_normalized_number(): void
    {
        $this->assertSame('99998888', ArkanTransferAdminController::normalizePhone('+965 9999-8888'));
        $this->assertSame('99998888', ArkanTransferAdminController::normalizePhone('0096599998888'));
        $this->assertSame('99998888', ArkanTransferAdminController::normalizePhone('99998888'));

        $this->seedOrderOutbox(); // customers +965 9999 8888 and b2b_customers 99998888
        User::factory()->create(['name' => 'Phone Twin', 'phone_e164' => '+96599998888', 'locale' => 'en']);

        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->get('/admin/settings/arkan/duplicate-phones')
            ->assertOk()->assertSee('99998888')->assertSee('Transfer Customer')->assertSee('Phone Twin');
    }

    public function test_manual_customer_linkage_is_recorded_once(): void
    {
        ['b2b_customer_id' => $b2bId] = $this->seedOrderOutbox();
        $admin = $this->makeSuperAdmin();
        $url = "/admin/settings/arkan/customer-transfer/{$b2bId}/link";

        $this->actingAs($admin)->post($url, ['arkan_customer_id' => 'ARK-CUST-7', 'confirm' => '1'])
            ->assertRedirect();
        $this->actingAs($admin)->post($url, ['arkan_customer_id' => 'ARK-CUST-8', 'confirm' => '1'])
            ->assertRedirect();

        $links = DB::table('arkan_import_links')
            ->where('target_table', 'b2b_customers')->where('target_id', $b2bId)->get();
        $this->assertCount(1, $links);
        $this->assertSame('ARK-CUST-7', $links->first()->source_key);
        $this->assertSame('wh_Customers', $links->first()->source_table);
    }
}
