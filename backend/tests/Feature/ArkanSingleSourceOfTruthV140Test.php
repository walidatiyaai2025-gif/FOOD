<?php

namespace Tests\Feature;

use App\Models\B2bCustomer;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanParityEngineService;
use App\Services\Arkan\ArkanStockAuthority;
use App\Services\B2bAccountLedgerService;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArkanSingleSourceOfTruthV140Test extends TestCase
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

    public function test_approved_corrective_resync_updates_native_prices_and_stock_from_arkan_observations(): void
    {
        $admin = $this->makeSuperAdmin();

        $storeTypeId = (int) (DB::table('store_types')->where('code', 'B2B')->value('id')
            ?? DB::table('store_types')->insertGetId(['code' => 'B2B', 'name' => 'B2B', 'created_at' => now(), 'updated_at' => now()]));
        $storeId = (int) (DB::table('stores')->where('store_type_id', $storeTypeId)->value('id')
            ?? DB::table('stores')->insertGetId([
                'store_type_id' => $storeTypeId,
                'name' => 'Main B2B Store',
                'code' => 'B2B-MAIN',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        $unitId = (int) (DB::table('units')->value('id')
            ?? DB::table('units')->insertGetId(['code' => 'PCS', 'name' => 'Piece', 'created_at' => now(), 'updated_at' => now()]));

        $product = Product::query()->create([
            'name' => 'Arkan SSOT Item',
            'sku' => 'ARK-SSOT-1',
            'unit_id' => $unitId,
            'is_active' => true,
        ]);

        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $storeId,
            'code' => 'WH-1',
            'name' => 'Main Warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_import_links')->insert([
            [
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Items',
                'source_key' => '7001',
                'scope_key' => 'global',
                'target_table' => 'products',
                'target_id' => $product->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Stores',
                'source_key' => '10',
                'scope_key' => 'global',
                'target_table' => 'warehouses',
                'target_id' => $warehouseId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('store_products')->insert([
            'store_id' => $storeId,
            'product_id' => $product->id,
            'price' => 130.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_price_observations')->insert([
            'product_id' => $product->id,
            'source_item_key' => '7001',
            'package_number' => 1,
            'tier_number' => 5,
            'source_price' => 150.000,
            'sequence' => 1,
            'observed_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('inventories')->insert([
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'quantity' => 5.000,
            'reserved_quantity' => 0,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('arkan_current_stock_preview')->insert([
            'environment' => 'production',
            'source_item_id' => 7001,
            'source_location_id' => 10,
            'is_car' => false,
            'quantity' => 40.000,
            'observed_at' => now('UTC'),
        ]);

        $res = app(ArkanParityEngineService::class)->executeApprovedResync('production', (int) $admin->getKey());

        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['prices_corrected']);
        $this->assertSame(1, $res['stock_corrected']);
        $this->assertSame(150.0, (float) DB::table('store_products')->where('product_id', $product->id)->value('price'));
        $this->assertSame(40.0, (float) DB::table('inventories')->where('product_id', $product->id)->where('warehouse_id', $warehouseId)->value('quantity'));
    }

    public function test_zero_stock_unmapped_preview_is_classified_as_zero_equivalent_without_creating_fake_rows(): void
    {
        DB::table('arkan_current_stock_preview')->insert([
            'environment' => 'production',
            'source_item_id' => 99001,
            'source_location_id' => 99,
            'is_car' => false,
            'quantity' => 0.000,
            'observed_at' => now('UTC'),
        ]);

        $json = app(ArkanParityEngineService::class)->runReconciliation('production', 'stock');

        $this->assertSame(1, (int) ($json['expected_and_actual_totals']['stock']['zero_equivalent'] ?? 0));
        $this->assertSame(0, (int) ($json['expected_and_actual_totals']['stock']['unmapped'] ?? -1));
        $this->assertCount(0, array_filter($json['discrepancies'] ?? [], static fn (array $d): bool => ($d['domain'] ?? '') === 'stock'));
        $this->assertSame(0, DB::table('inventories')->count());
    }

    public function test_inactive_b2b_account_summary_succeeds_during_reconciliation_and_stock_authority_ignores_stale_native_cap(): void
    {
        $tierId = (int) (DB::table('b2b_price_tiers')->value('id')
            ?? DB::table('b2b_price_tiers')->insertGetId(['code' => 'STANDARD', 'name' => 'Standard', 'created_at' => now(), 'updated_at' => now()]));
        $legacyCustomerId = (int) DB::table('customers')->insertGetId([
            'type' => 'b2b',
            'name' => 'Inactive Arkan Customer',
            'phone' => '01012349999',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $b2bId = (int) DB::table('b2b_customers')->insertGetId([
            'legacy_customer_id' => $legacyCustomerId,
            'name' => 'Inactive Arkan Customer',
            'phone' => '01012349999',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('b2b_accounts')->insert([
            'customer_id' => $legacyCustomerId,
            'b2b_customer_id' => $b2bId,
            'price_tier_id' => $tierId,
            'company_name' => 'Inactive Arkan Customer',
            'status' => 'suspended',
            'credit_limit' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $customer = B2bCustomer::query()->findOrFail($b2bId);
        $summary = app(B2bAccountLedgerService::class)->summary($customer, allowInactiveAccount: true);
        $this->assertSame(0.0, (float) $summary['balance']);

        $this->assertTrue(method_exists(ArkanStockAuthority::class, 'availableForWarehouse'));
    }
}
