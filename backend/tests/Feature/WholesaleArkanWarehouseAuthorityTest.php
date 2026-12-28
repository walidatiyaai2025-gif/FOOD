<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Customer;
use App\Models\User;
use App\Services\WholesalePrincipal;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class WholesaleArkanWarehouseAuthorityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    protected function tearDown(): void
    {
        app()->detectEnvironment(static fn (): string => 'testing');
        parent::tearDown();
    }

    public function test_staging_catalog_and_checkout_use_configured_arkan_warehouse_not_empty_local(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();

        // Empty local canonical warehouse: the exact staging trap. It must
        // never win over the configured Arkan warehouse outside testing.
        $localWarehouseId = $this->warehouse($storeId, WholesalePrincipal::WAREHOUSE_CODE, 'Empty Local');
        $arkanWarehouseId = $this->warehouse($storeId, 'FDX-STORE-17', 'Arkan Main');
        $this->mapArkanWarehouse('17', $arkanWarehouseId);
        config()->set('arkan.canonical_warehouse_source_key', '17');
        config()->set('checkout.minimum_merchandise_total_egp', 0);

        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-WH-PC', 'name' => 'Piece', 'decimal_places' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b', 'code' => 'ARKAN-WH-CAT',
            'name' => 'Arkan Warehouse Catalog', 'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId, 'unit_id' => $unitId,
            'sku' => 'FDX-1701', 'name' => 'Arkan Stocked Item', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_products')->insert([
            'store_id' => $storeId, 'product_id' => $productId, 'price' => 20,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Real stock exists only in the Arkan warehouse.
        DB::table('inventories')->insert([
            'warehouse_id' => $arkanWarehouseId, 'product_id' => $productId,
            'quantity' => 50, 'reserved_quantity' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Staging B2B Buyer', 'email' => 'staging-b2b@example.test',
            'password' => 'password123', 'locale' => 'ar', 'is_active' => true,
            'is_platform_customer' => true,
        ]);
        $legacy = Customer::query()->create([
            'user_id' => $user->id, 'type' => 'b2b',
            'name' => 'Staging B2B Buyer', 'email' => $user->email,
        ]);
        $b2bCustomerId = (int) DB::table('b2b_customers')->insertGetId([
            'legacy_customer_id' => $legacy->id, 'user_id' => $user->id,
            'name' => 'Staging B2B Buyer', 'email' => $user->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tierId = (int) DB::table('b2b_price_tiers')->where('code', 'STANDARD')->value('id');
        DB::table('b2b_accounts')->insert([
            'customer_id' => $legacy->id, 'b2b_customer_id' => $b2bCustomerId,
            'price_tier_id' => $tierId, 'company_name' => 'Staging B2B Buyer',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('b2b_price_rules')->insert([
            'price_tier_id' => $tierId, 'store_id' => $storeId,
            'product_id' => $productId, 'unit_price' => 20,
            'minimum_quantity' => 1, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $address = Address::query()->create([
            'customer_id' => $legacy->id, 'b2b_customer_id' => $b2bCustomerId,
            'label' => 'Warehouse',
            'line1' => 'Street 1', 'city' => 'Cairo', 'area' => 'Nasr City',
            'country_code' => 'EG', 'is_default' => true,
        ]);

        app()->detectEnvironment(static fn (): string => 'staging');

        $this->assertSame($arkanWarehouseId, app(WholesalePrincipal::class)->warehouseId());
        $this->assertNotSame($localWarehouseId, app(WholesalePrincipal::class)->warehouseId());

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/b2b/products?store_id='.$storeId)
            ->assertOk()
            ->assertJsonFragment([
                'id' => $productId,
                'available_quantity' => 50,
                'is_available' => true,
            ]);

        $this->postJson('/api/v1/cart/items', [
            'store_id' => $storeId, 'product_id' => $productId, 'quantity' => 2,
        ])->assertCreated();

        $response = $this->withHeader('Idempotency-Key', 'staging-arkan-warehouse-0001')
            ->postJson('/api/v1/checkout', [
                'store_id' => $storeId,
                'address_id' => $address->id,
                'payment_method' => 'cash_on_delivery',
            ])->assertCreated();

        $orderId = (int) $response->json('id');
        $this->assertSame(
            $arkanWarehouseId,
            (int) DB::table('orders')->where('id', $orderId)->value('warehouse_id'),
        );
        $this->assertSame(2.0, (float) DB::table('inventories')
            ->where('warehouse_id', $arkanWarehouseId)
            ->where('product_id', $productId)
            ->value('reserved_quantity'));
    }

    public function test_staging_without_configured_arkan_warehouse_fails_closed_despite_local_warehouse(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $this->warehouse($storeId, WholesalePrincipal::WAREHOUSE_CODE, 'Empty Local');
        config()->set('arkan.canonical_warehouse_source_key', '');

        app()->detectEnvironment(static fn (): string => 'staging');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY must be configured');
        app(WholesalePrincipal::class)->warehouseId();
    }

    public function test_staging_rejects_arkan_mapping_to_warehouse_outside_wholesale_store(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $this->warehouse($storeId, WholesalePrincipal::WAREHOUSE_CODE, 'Empty Local');

        $retailTypeId = (int) DB::table('store_types')->where('code', 'B2C')->value('id');
        $retailStoreId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $retailTypeId, 'code' => 'RETAIL-WRONG-WH',
            'name' => 'Retail Wrong Warehouse', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $wrongWarehouseId = $this->warehouse($retailStoreId, 'FDX-STORE-99', 'Wrong Store Warehouse');
        $this->mapArkanWarehouse('99', $wrongWarehouseId);
        config()->set('arkan.canonical_warehouse_source_key', '99');

        app()->detectEnvironment(static fn (): string => 'staging');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Configured Arkan warehouse is not active in the wholesale store.');
        app(WholesalePrincipal::class)->warehouseId();
    }

    private function warehouse(int $storeId, string $code, string $name): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'store_id' => $storeId, 'code' => $code, 'name' => $name,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function mapArkanWarehouse(string $sourceKey, int $warehouseId): void
    {
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Stores',
            'source_key' => $sourceKey,
            'target_table' => 'warehouses',
            'scope_key' => 'global',
            'target_id' => $warehouseId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
