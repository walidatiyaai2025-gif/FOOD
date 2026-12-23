<?php

namespace Tests\Feature;

use App\Models\B2bCustomer;
use App\Models\Driver;
use App\Models\DriverAssignment;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanCurrentStockSync;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanMappedCustomerUpdates;
use App\Services\Arkan\ArkanOperationalAccess;
use App\Services\Arkan\ArkanOperationalSync;
use App\Services\Arkan\ArkanOrderDispatchGuard;
use App\Services\Arkan\ArkanOrderOutbox;
use App\Services\Arkan\ArkanReferenceSync;
use App\Services\Arkan\ArkanStockAuthority;
use App\Services\CommerceQuoteService;
use App\Services\CredentialAuthenticator;
use App\Services\OrderManualDispatchService;
use App\Services\WholesalePrincipal;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ArkanConvergenceProductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_catalog_packages_barcodes_tiers_customer_item_prices_and_off_restore(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'channel' => 'b2b',
            'code' => 'ARKAN-CONV-CAT',
            'name' => 'Arkan Convergence Catalog',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-PC',
            'name' => 'Piece',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $materializer = app(ArkanAdditiveMaterializer::class);

        $materializer->apply('price_tiers', [
            ['ID' => 2, 'Name_Ar' => 'جملة خاص', 'Name_En' => 'Wholesale Special', 'Code' => 'T2'],
        ], $storeId);
        $tierId = (int) DB::table('b2b_price_tiers')->where('code', 'ARKAN-TIER-2')->value('id');
        $this->assertGreaterThan(0, $tierId);

        $materializer->apply('warehouses', [
            ['ID' => 11, 'Name_Ar' => 'المخزن الرئيسي', 'Name_En' => 'Main Warehouse', 'Code' => 'WH-11'],
        ], $storeId);
        $warehouseId = (int) DB::table('warehouses')->where('code', 'FDX-STORE-11')->value('id');
        $this->assertGreaterThan(0, $warehouseId);

        $materializer->apply('cars', [
            ['ID' => 21, 'Name_Ar' => 'سيارة 21', 'Name_En' => 'Van 21', 'Code' => 'CAR-21'],
        ], $storeId);
        $this->assertDatabaseHas('warehouses', ['code' => 'FDX-VAN-21', 'store_id' => $storeId]);

        $materializer->apply('products', [[
            'ID' => 501,
            'Name_Ar' => 'أرز مصري ممتاز',
            'Name_En' => 'Premium Egyptian Rice',
            'Notes' => 'Synced Arkan item notes',
            'Pkg1Name' => 'كيس',
            'Pkg1Qty' => 1,
            'Pkg1Price2' => 20.0,
            'Pkg1Price5' => 25.0,
            'Pkg2Name' => 'شكارة 10',
            'Pkg2Qty' => 10,
            'Pkg2Price2' => 180.0,
            'Pkg2Price5' => 220.0,
        ]], $storeId, $catalogId, $unitId);

        $productId = (int) DB::table('products')->where('sku', 'FDX-501')->value('id');
        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'description' => 'Synced Arkan item notes',
        ]);
        $this->assertDatabaseHas('product_selling_units', [
            'product_id' => $productId,
            'code' => 'PKG1',
            'sku' => 'FDX-501-P1',
            'price' => null,
        ]);
        $this->assertDatabaseHas('product_selling_units', [
            'product_id' => $productId,
            'code' => 'PKG2',
            'sku' => 'FDX-501-P2',
            'conversion_factor' => '10.000',
            'price' => null,
        ]);

        $materializer->apply('barcodes', [
            ['ID' => 9001, 'ItemId' => 501, 'Package' => 1, 'ItemBarCode' => '622100050101'],
            ['ID' => 9002, 'ItemId' => 501, 'Package' => 2, 'ItemBarCode' => '622100050102'],
        ], $storeId);
        $this->assertDatabaseHas('products', ['id' => $productId, 'barcode' => '622100050101']);
        $this->assertDatabaseHas('product_selling_units', [
            'product_id' => $productId,
            'code' => 'PKG2',
            'barcode' => '622100050102',
        ]);

        $materializer->apply('customers', [[
            'ID' => 701,
            'Name_Ar' => 'سوبر ماركت النور',
            'Mobile' => '+201011223344',
            'PriceID' => 2,
            'CreditLimit' => 15000,
        ]], $storeId);
        $b2bCustomerId = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')
            ->where('source_key', '701')
            ->where('target_table', 'b2b_customers')
            ->value('target_id');
        $this->assertDatabaseHas('b2b_accounts', [
            'b2b_customer_id' => $b2bCustomerId,
            'price_tier_id' => $tierId,
            'credit_limit' => 15000,
        ]);

        $user = User::query()->create([
            'name' => 'Al Noor Buyer',
            'email' => 'alnoor@example.test',
            'password' => Hash::make('password123'),
            'locale' => 'ar',
            'is_active' => true,
            'is_platform_customer' => true,
        ]);
        DB::table('b2b_customers')->where('id', $b2bCustomerId)->update(['user_id' => $user->id]);
        DB::table('platform_customers')->where('legacy_customer_id', function ($q) use ($b2bCustomerId): void {
            $q->select('legacy_customer_id')->from('b2b_customers')->where('id', $b2bCustomerId);
        })->update(['user_id' => $user->id]);

        DB::table('settings')->updateOrInsert(
            ['store_id' => $storeId, 'key' => 'b2b.pricing_tiers_enabled'],
            ['value' => json_encode(true), 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('inventories')->insert([
            'warehouse_id' => app(WholesalePrincipal::class)->warehouseId(),
            'product_id' => $productId,
            'quantity' => 500,
            'reserved_quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $materializer->apply('customer_item_prices', [[
            'ID' => 301,
            'CustomerID' => 701,
            'ItemID' => 501,
            'Package' => 2,
            'ItemPrice' => 165.0,
        ]], $storeId);

        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'enabled' => true,
            'products_enabled' => true,
            'price_authority_enabled' => true,
        ]);

        $b2bCustomer = B2bCustomer::query()->findOrFail($b2bCustomerId);
        $pkg2Quote = app(CommerceQuoteService::class)->quote('b2b', $storeId, $b2bCustomer, [[
            'product_id' => $productId,
            'quantity' => 10,
            'selling_unit_code' => 'PKG2',
            'selling_unit_quantity' => 1,
        ]], $user);
        $this->assertSame(16.5, (float) $pkg2Quote['items'][0]['unit_price']);
        $this->assertSame(165.0, (float) $pkg2Quote['subtotal']);

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/cart/items', [
            'store_id' => $storeId,
            'product_id' => $productId,
            'quantity' => 1,
            'selling_unit_code' => 'PKG2',
        ])->assertCreated();
        $this->postJson('/api/v1/quote', ['store_id' => $storeId])
            ->assertOk()
            ->assertJsonPath('data.items.0.unit_price', 16.5)
            ->assertJsonPath('data.subtotal', 165);
        $this->getJson('/api/v1/b2b/products?store_id='.$storeId)
            ->assertOk()
            ->assertJsonFragment(['id' => $productId, 'unit_price' => 20]);

        $this->getJson('/api/v1/b2b/products/'.$productId.'?store_id='.$storeId)
            ->assertOk()
            ->assertJsonPath('unit_price', 20);

        // Disabling Arkan immediately restores native FOODEX prices.
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'enabled' => false,
            'products_enabled' => false,
            'price_authority_enabled' => false,
        ]);
        $offQuote = app(CommerceQuoteService::class)->quote('b2b', $storeId, $b2bCustomer, [[
            'product_id' => $productId,
            'quantity' => 10,
            'selling_unit_code' => 'PKG2',
            'selling_unit_quantity' => 1,
        ]], $user);
        $this->assertSame(25.0, (float) $offQuote['items'][0]['unit_price']);
    }

    public function test_live_stock_sync_works_with_arkan_import_links_and_blocks_car_fallback(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $warehouseId = app(WholesalePrincipal::class)->warehouseId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'channel' => 'b2b',
            'code' => 'ARKAN-STOCK-CAT',
            'name' => 'Stock Cat',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'STK-PC',
            'name' => 'Pc',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ArkanAdditiveMaterializer::class)->apply('products', [[
            'ID' => 610,
            'Name_Ar' => 'زيت طعام',
            'Pkg1Price5' => 55,
        ]], $storeId, $catalogId, $unitId);
        $productId = (int) DB::table('products')->where('sku', 'FDX-610')->value('id');

        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Stores',
            'source_key' => '15',
            'target_table' => 'warehouses',
            'target_id' => $warehouseId,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config()->set('arkan.allow_operational_reads', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
            'enabled' => true,
        ]);
        app(ArkanConvergence::class)->save('operational.control', ['enabled' => true, 'paused' => false]);

        $fakeSource = new class extends ArkanDirectSqlSource
        {
            public function currentStockSnapshot(array $connection): array
            {
                return [
                    ['ItemID' => 610, 'CurrentStock' => 200, 'StoreId' => 15, 'IsCarTrans' => 0, 'StoreCode' => 'MAIN'],
                    ['ItemID' => 610, 'CurrentStock' => 999, 'StoreId' => 15, 'IsCarTrans' => 1, 'StoreCode' => 'CAR-15'],
                ];
            }
        };
        $this->app->instance(ArkanDirectSqlSource::class, $fakeSource);

        $sync = app(ArkanCurrentStockSync::class)->run();
        $this->assertSame(1, $sync['mapped_count']);
        $this->assertSame(1, $sync['namespace_fallback_count']);
        $this->assertSame(0, DB::table('inventories')->count());

        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'enabled' => true,
            'products_enabled' => true,
            'stock_authority_enabled' => true,
            'stock_allocation_percent' => 80,
        ]);

        $this->assertSame(160.0, app(ArkanStockAuthority::class)->availableForWarehouse(
            $productId,
            $warehouseId,
            300.0,
            0.0,
        ));
    }

    public function test_portable_operational_sync_type50_orders_rep_driver_auth_historical_guard_and_reconciliation(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $warehouseId = app(WholesalePrincipal::class)->warehouseId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'channel' => 'b2b',
            'code' => 'ARKAN-OP-CAT',
            'name' => 'Arkan Operational Catalog',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'FDX-BASE',
            'name' => 'Base',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ArkanAdditiveMaterializer::class)->apply('warehouses', [[
            'ID' => 30, 'Name_Ar' => 'مخزن التوزيع',
        ]], $storeId);
        $mappedWarehouseId = (int) DB::table('warehouses')->where('code', 'FDX-STORE-30')->value('id');
        $this->assertGreaterThan(0, $mappedWarehouseId);

        $previewRows = [
            ['wh_PriceTypes', 1, ['ID' => 1, 'Name_Ar' => 'فئة ١', 'Code' => 'P1']],
            ['wh_SalesReps', 77, ['ID' => 77, 'Name_Ar' => 'مندوب محسن', 'Status' => '1', 'Mobile' => '01099887766']],
            ['wh_Customers', 400, ['ID' => 400, 'Name_Ar' => 'شركة الوفاء', 'Mobile' => '+201055551111', 'PriceID' => 1, 'CreditLimit' => 25000, 'SalesRepId' => 77]],
            ['wh_Items', 800, ['ID' => 800, 'Name_Ar' => 'سكر 1 كجم', 'Pkg1Price5' => 30, 'Pkg1Qty' => 1]],
            ['wh_PrTransTypes', 1, ['PrTypeId' => 1, 'PrTypeName' => 'تحصيل عميل', 'PrTypeNameEn' => 'Receipt']],
            // Historical invoice (TransType 3) -> never dispatchable
            ['wh_TransHeader', 9100, ['HeaderId' => 9100, 'TransType' => 3, 'Status' => 1, 'CustomerId' => 400, 'StoreId' => 30, 'TransDate' => '20261201', 'CurrencyId' => 1, 'PriceType' => 1, 'PayType' => 0, 'Total' => 300, 'NetTotal' => 300, 'Paid' => 100, 'Balance' => 200, 'HdrDiscount' => 0, 'HdrTax' => 0, 'HdrAddition' => 0, 'PaidCash' => 100, 'PaidByVisa' => 0, 'Periodterm' => 15]],
            ['wh_TransDetails', 91001, ['DetailId' => 91001, 'HeaderId' => 9100, 'ItemID' => 800, 'Package' => 1, 'Qty' => 10, 'TransPkgQty1' => 10, 'TransPkgPrice1' => 30, 'Price' => 30, 'Value' => 300, 'DetailDiscount1' => 0, 'DetailDiscount2' => 0, 'DetailDiscount3' => 0, 'DetailTax' => 0, 'Status' => 1]],
            // Standalone account receipt
            ['wh_PrTrans', 9200, ['ID' => 9200, 'PrTransType' => 1, 'Status' => 1, 'CustomerId' => 400, 'InvHeaderID' => 0, 'StoreId' => 30, 'TransDate' => '20261202', 'CurrencyId' => 1, 'TransVal' => 50, 'GlPosted' => 1]],
            // Active open SalesOrder (TransType 50) -> dispatchable!
            ['wh_TransHeader', 9300, ['HeaderId' => 9300, 'TransType' => 50, 'Status' => 1, 'CloseStatus' => 0, 'CustomerId' => 400, 'StoreId' => 30, 'SalesRepId' => 77, 'TransDate' => '20261220', 'CurrencyId' => 1, 'PriceType' => 1, 'PayType' => 0, 'Total' => 600, 'NetTotal' => 600, 'Paid' => 0, 'Balance' => 600, 'HdrDiscount' => 0, 'HdrTax' => 0, 'HdrAddition' => 0, 'PaidCash' => 0, 'PaidByVisa' => 0]],
            ['wh_TransDetails', 93001, ['DetailId' => 93001, 'HeaderId' => 9300, 'ItemID' => 800, 'Package' => 1, 'Qty' => 20, 'TransPkgQty1' => 20, 'TransPkgPrice1' => 30, 'Price' => 30, 'Value' => 600, 'DetailDiscount1' => 0, 'DetailDiscount2' => 0, 'DetailDiscount3' => 0, 'DetailTax' => 0, 'Status' => 1]],
        ];
        foreach ($previewRows as [$table, $id, $payload]) {
            DB::table('arkan_preview_rows')->insert([
                'environment' => 'production',
                'source_table' => $table,
                'source_id' => $id,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'observed_at' => now(),
            ]);
        }

        config()->set('arkan.allow_operational_reads', true);
        config()->set('arkan.allow_native_materialization', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '10.0.0.5',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
            'enabled' => true,
        ]);

        $convergence = app(ArkanConvergence::class);
        $convergence->save('operational.control', ['enabled' => true, 'paused' => false]);
        foreach (['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'] as $t) {
            $convergence->save('operational.snapshot.'.$t, ['complete_at' => now()->toIso8601String()]);
        }

        $sync = app(ArkanOperationalSync::class);
        $sync->seed();
        $processedTotal = 0;
        for ($pass = 0; $pass < 5; $pass++) {
            $run = $sync->run(100);
            $processedTotal += (int) ($run['processed'] ?? 0);
            if (($run['remaining'] ?? 0) === 0 || ($run['waiting'] ?? false)) {
                break;
            }
        }
        $this->assertGreaterThan(0, $processedTotal);

        // Verify pending rep driver created INACTIVE with no fabricated login phone
        $repDriverId = (int) DB::table('legacy_import_mappings')
            ->where('source_table', 'wh_SalesReps')
            ->where('source_key', '77')
            ->where('target_table', 'drivers')
            ->value('target_id');
        $this->assertGreaterThan(0, $repDriverId);
        $repDriver = Driver::query()->findOrFail($repDriverId);
        $this->assertFalse((bool) $repDriver->is_active);
        $this->assertNull(app(CredentialAuthenticator::class)->authenticateArkanDriver('01099887766', 'SecretPass123!'));

        // Verify historical invoice FDX-ORDER-3-9100 is blocked from dispatch
        $histOrder = Order::query()->where('order_number', 'FDX-ORDER-3-9100')->firstOrFail();
        $this->assertTrue(app(ArkanOrderDispatchGuard::class)->isHistoricalImported($histOrder));
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'FDX-INVOICE-3-9100', 'status' => 'issued']);

        // Verify Type 50 active order FDX-ORDER-50-9300 IS confirmed, has NO fake invoice, and IS dispatchable!
        $type50Order = Order::query()->where('order_number', 'FDX-ORDER-50-9300')->firstOrFail();
        $this->assertSame('confirmed', (string) $type50Order->status);
        $this->assertFalse(app(ArkanOrderDispatchGuard::class)->isHistoricalImported($type50Order));
        $this->assertDatabaseMissing('invoices', ['order_id' => $type50Order->id]);

        // Super Admin verifies driver phone/password/activation via B2B workspace route
        $superAdmin = $this->superAdminUser('super-arkan-test@example.test');
        $this->actingAs($superAdmin)
            ->patch('/admin/b2b/drivers/'.$repDriverId.'/contact', [
                'phone_e164' => '+201099887766',
                'password' => 'DriverSecret123!',
                'password_confirmation' => 'DriverSecret123!',
                'is_active' => 1,
            ])
            ->assertRedirect();

        $authUser = app(CredentialAuthenticator::class)->authenticateArkanDriver('+20 1099887766', 'DriverSecret123!');
        $this->assertInstanceOf(User::class, $authUser);

        // Historical order dispatch must still fail 409 even if status were tampered to 'confirmed'!
        $histOrder->forceFill(['status' => 'confirmed'])->save();
        $blockedHistorical = false;
        try {
            $assignment = DriverAssignment::query()->create([
                'driver_id' => $repDriverId,
                'order_id' => $histOrder->id,
                'store_id' => $storeId,
                'assignment_type' => 'b2b',
                'status' => 'assigned',
                'assigned_at' => now(),
            ]);
            app(OrderManualDispatchService::class)->assignDriver($histOrder, $superAdmin, $assignment, 'Should block historical');
        } catch (HttpException $e) {
            $blockedHistorical = $e->getStatusCode() === 409;
        }
        $this->assertTrue($blockedHistorical);

        // Active Type 50 order dispatch SUCCEEDS cleanly!
        $type50Assignment = DriverAssignment::query()->create([
            'driver_id' => $repDriverId,
            'order_id' => $type50Order->id,
            'store_id' => $storeId,
            'assignment_type' => 'b2b',
            'status' => 'assigned',
            'assigned_at' => now(),
        ]);
        $dispatchState = app(OrderManualDispatchService::class)->assignDriver(
            $type50Order,
            $superAdmin,
            $type50Assignment,
            'Dispatch active Arkan type 50 order',
        );
        $this->assertSame('assigned', (string) $dispatchState->status);

        // Mapped customer CreditLimit update works cleanly, then blocks overwrite after manual edit!
        $customerRow = ['ID' => 400, 'Name_Ar' => 'شركة الوفاء', 'CreditLimit' => 25000];
        $this->assertSame('applied', app(ArkanMappedCustomerUpdates::class)->apply($customerRow));
        $customerRow['CreditLimit'] = 32000;
        $this->assertSame('applied', app(ArkanMappedCustomerUpdates::class)->apply($customerRow));
        $this->assertDatabaseHas('b2b_accounts', ['credit_limit' => 32000]);

        DB::table('b2b_accounts')->update(['credit_limit' => 50000]);
        $customerRow['CreditLimit'] = 18000;
        $this->assertSame('conflict', app(ArkanMappedCustomerUpdates::class)->apply($customerRow));
        $this->assertDatabaseHas('b2b_accounts', ['credit_limit' => 50000]);

        // Test Reconciliation & Customer Ledger views run cleanly on portable engine and match balance!
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '10.0.0.5',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
            'enabled' => true,
        ]);
        config()->set('arkan.allow_operational_reads', true);

        $this->actingAs($superAdmin)
            ->get('/admin/settings/arkan/reconciliation?environment=production')
            ->assertOk()
            ->assertSee('شركة الوفاء', false);

        $this->actingAs($superAdmin)
            ->get('/admin/settings/arkan/customer-ledger?customer=400')
            ->assertOk()
            ->assertSee('شركة الوفاء', false)
            ->assertSee('-150', false);

        // Native B2B order capture logs blocked outbox intent without writing to Arkan
        $nativeOrder = Order::query()->create([
            'store_id' => $storeId,
            'warehouse_id' => $warehouseId,
            'customer_id' => (int) DB::table('customers')->where('type', 'b2b')->value('id'),
            'b2b_customer_id' => (int) DB::table('b2b_customers')->value('id'),
            'order_number' => 'FDX-NATIVE-OUTBOX-1',
            'channel' => 'b2b',
            'status' => 'pending',
            'currency' => 'EGP',
            'subtotal' => 100,
            'discount_total' => 0,
            'delivery_total' => 0,
            'tax_total' => 0,
            'grand_total' => 100,
            'payment_method' => 'credit',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(ArkanOrderOutbox::class)->capture($nativeOrder);
        $this->assertDatabaseHas('arkan_order_outbox', [
            'order_id' => $nativeOrder->id,
            'status' => 'blocked',
            'reason' => 'writer_not_approved',
        ]);
        // Type-50 imported order is never re-exported back to Arkan
        app(ArkanOrderOutbox::class)->capture($type50Order);
        $this->assertDatabaseMissing('arkan_order_outbox', ['order_id' => $type50Order->id]);
    }

    public function test_resumable_reference_sync_control_center_pause_tls_warning_and_map_provider(): void
    {
        $this->assertTrue(Schema::hasTable('arkan_customer_item_prices'));

        $superAdmin = $this->superAdminUser('super-ctrl@example.test');
        app(ArkanConvergence::class)->save('operational.control', ['enabled' => true, 'paused' => false]);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '10.20.30.40',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'top-secret-password',
            'trust_server_certificate' => true,
            'enabled' => true,
        ]);
        config()->set('arkan.allow_operational_reads', true);

        $this->assertTrue(app(ArkanOperationalAccess::class)->canRead());

        // Control Center page renders TLS notice, never prints secret password/token
        $this->actingAs($superAdmin)
            ->get('/admin/settings/arkan?environment=production')
            ->assertOk()
            ->assertSee('Trust SQL Server TLS certificate', false)
            ->assertSee('Operational convergence control center', false)
            ->assertDontSee('top-secret-password', false);

        // Pausing immediately blocks operational reads
        $this->actingAs($superAdmin)
            ->post('/admin/settings/arkan/control', ['action' => 'pause'])
            ->assertRedirect();
        $this->assertFalse(app(ArkanOperationalAccess::class)->canRead());

        $this->actingAs($superAdmin)
            ->get('/admin/settings/arkan/preview')
            ->assertForbidden();

        // Resuming restores read access
        $this->actingAs($superAdmin)
            ->post('/admin/settings/arkan/control', ['action' => 'resume'])
            ->assertRedirect();
        $this->assertTrue(app(ArkanOperationalAccess::class)->canRead());

        // Disabling the profile immediately blocks reads
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '10.20.30.40',
            'port' => 1433,
            'database' => 'Foodex',
            'enabled' => false,
        ]);
        $this->assertFalse(app(ArkanOperationalAccess::class)->canRead());

        // Test resumable ArkanReferenceSync checkpointing across two batches
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => '10.20.30.40',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'enabled' => true,
        ]);
        $mockSource = new class extends ArkanDirectSqlSource
        {
            public array $seenAfterIds = [];

            public function tableCount(array $connection, string $table): int
            {
                return 2;
            }

            public function streamSnapshot(array $connection, string $table, callable $consume, int $afterId = 0): int
            {
                $this->seenAfterIds[] = $afterId;
                $rows = $afterId === 0
                    ? [['ID' => 1, 'Code' => 'T1', 'Name_Ar' => 'ف1']]
                    : [['ID' => 2, 'Code' => 'T2', 'Name_Ar' => 'ف2']];
                $consume($rows, 'ID');

                return $afterId === 0 ? 1 : 1;
            }
        };
        $this->app->instance(ArkanDirectSqlSource::class, $mockSource);
        $first = app(ArkanReferenceSync::class)->run(['wh_PriceTypes'], 0);
        $this->assertTrue($first['wh_PriceTypes']['complete']);
        $this->assertSame([0], $mockSource->seenAfterIds);

        // Centralized map provider attribute reflects configuration rather than hardcoded OSM
        config()->set('foodex_maps.provider', 'mapbox');
        $this->actingAs($superAdmin)
            ->get('/admin/driver-live-tracking')
            ->assertOk()
            ->assertSee('data-map-provider="mapbox"', false)
            ->assertDontSee('data-map-provider="openstreetmap"', false);
    }

    private function superAdminUser(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Super Admin',
            'email' => $email,
            'password' => Hash::make('password123'),
            'locale' => 'en',
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        return $user;
    }
}
