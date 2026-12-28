<?php

namespace Tests\Feature;

use App\Domain\Updater\LaravelUpdateRuntime;
use App\Models\B2bCustomer;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\CanonicalWarehouseConfigurationException;
use App\Services\CommerceQuoteService;
use App\Services\ProductAvailabilityService;
use App\Services\WholesaleAppCatalogPolicy;
use App\Services\WholesalePrincipal;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ArkanWarehouseSelectorOffersBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
        config()->set('arkan.canonical_warehouse_source_key', '');
    }

    protected function tearDown(): void
    {
        app()->detectEnvironment(static fn (): string => 'testing');
        parent::tearDown();
    }

    public function test_selector_setting_beats_env_and_invalid_never_arbitrary(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $envWh = $this->warehouse($storeId, 'FDX-STORE-17');
        $selectedWh = $this->warehouse($storeId, 'FDX-STORE-18');
        $this->map('17', $envWh);
        $this->map('18', $selectedWh);
        config()->set('arkan.canonical_warehouse_source_key', '17');

        $this->saveSettings(['canonical_warehouse_source_key' => '18']);
        $this->assertSame($selectedWh, app(WholesalePrincipal::class)->warehouseId());
        $this->assertSame(['17', '18'], collect(app(ArkanIntegrationSettings::class)
            ->mappedCanonicalWarehouses($storeId))->pluck('source_key')->sort()->values()->all());

        $this->saveSettings(['canonical_warehouse_source_key' => '']);
        $this->assertSame($envWh, app(WholesalePrincipal::class)->warehouseId());

        $this->saveSettings(['canonical_warehouse_source_key' => '99']);
        $this->expectException(CanonicalWarehouseConfigurationException::class);
        app(WholesalePrincipal::class)->warehouseId();
    }

    public function test_missing_warehouse_empty_catalog_and_unavailable_not_500_b2c_unaffected(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        app()->detectEnvironment(static fn (): string => 'staging');

        $query = app(WholesaleAppCatalogPolicy::class)
            ->restrictToAvailableStock(DB::table('products'), $storeId);
        $this->assertSame(0, $query->count());

        $availability = app(ProductAvailabilityService::class)->forStoreProduct($storeId, 123456);
        $this->assertSame(0.0, $availability['available_quantity']);
        $this->assertFalse($availability['is_available']);

        $retailType = (int) DB::table('store_types')->where('code', 'B2C')->value('id');
        $retailId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $retailType, 'code' => 'RETAIL-OK', 'name' => 'Retail',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $retail = app(ProductAvailabilityService::class)->forStoreProduct($retailId, 123456);
        $this->assertTrue($retail['is_available']);
    }

    public function test_integrated_b2b_offers_disabled_default_and_coupon_blocked_in_quote(): void
    {
        $settings = app(ArkanIntegrationSettings::class);
        $this->assertTrue($settings->snapshot()['integrated_b2b_offers_disabled']);
        $this->saveSettings(['enabled' => true]);
        $this->assertTrue($settings->integratedB2bOffersDisabled());

        $storeId = app(WholesalePrincipal::class)->storeId();
        $customerId = (int) DB::table('b2b_customers')->insertGetId([
            'name' => 'Buyer', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyId = (int) DB::table('customers')->insertGetId([
            'name' => 'Buyer', 'type' => 'b2b', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('b2b_accounts')->insert([
            'customer_id' => $legacyId,
            'b2b_customer_id' => $customerId, 'company_name' => 'Buyer Co',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customer = B2bCustomer::query()->findOrFail($customerId);
        $quotes = app(CommerceQuoteService::class);

        $quote = $quotes->quote('b2b', $storeId, $customer, [], null, null, null, false);
        $this->assertTrue($quote['integrated_b2b_offers_disabled']);
        $this->assertSame(0.0, (float) $quote['discount_total']);

        try {
            $quotes->quote('b2b', $storeId, $customer, [], null, 'SAVE10', null, false);
            $this->fail('Coupon must be blocked for integrated B2B.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('disabled for integrated B2B', $e->errors()['coupon_code'][0]);
        }

        $this->saveSettings(['enabled' => true, 'integrated_b2b_offers_disabled' => false]);
        $this->assertFalse($settings->integratedB2bOffersDisabled());
    }

    public function test_prune_selection_keeps_newest_verified_and_only_usable(): void
    {
        $now = strtotime('2026-12-28 00:00:00 UTC');
        $old = $now - 90 * 86400;
        $delete = LaravelUpdateRuntime::selectBackupsToPrune([
            ['reference' => 'db-newest-verified', 'kind' => 'database', 'created_at' => $old, 'verified' => true],
            ['reference' => 'db-older-verified', 'kind' => 'database', 'created_at' => $old - 86400, 'verified' => true],
            ['reference' => 'db-recent', 'kind' => 'database', 'created_at' => $now - 86400, 'verified' => false],
            ['reference' => 'files-only', 'kind' => 'files', 'created_at' => $old, 'verified' => true],
        ], 30, $now);
        $this->assertSame(['db-older-verified'], $delete);

        // No verified backup: newest overall (only usable) is kept.
        $delete = LaravelUpdateRuntime::selectBackupsToPrune([
            ['reference' => 'a', 'kind' => 'database', 'created_at' => $old, 'verified' => false],
            ['reference' => 'b', 'kind' => 'database', 'created_at' => $old - 86400, 'verified' => false],
        ], 30, $now);
        $this->assertSame(['b'], $delete);
    }

    public function test_arabic_repair_expanded_targets_with_field_diagnostics(): void
    {
        foreach (['platform_customers', 'b2b_customers', 'b2b_accounts', 'users'] as $domain) {
            $this->assertArrayHasKey($domain, ArkanArabicRepairService::TARGETS);
        }
        DB::table('b2b_customers')->insert([
            'name' => '???? ????', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $scan = app(ArkanArabicRepairService::class)->scan('local');
        $this->assertSame(1, $scan['domains']['b2b_customers']['fields']['name']['corrupted']);
        $this->assertSame('b2b_customers', $scan['domains']['b2b_customers']['table']);
        $this->assertArrayHasKey('fields', $scan['domains']['users']);
    }

    private function saveSettings(array $overrides): void
    {
        app(ArkanIntegrationSettings::class)->save(array_merge([
            'environment' => 'local', 'mode' => 'direct_sql', 'port' => 1433,
            'host' => '', 'database' => 'Foodex', 'username' => '', 'endpoint' => '',
        ], $overrides));
    }

    private function warehouse(int $storeId, string $code): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'store_id' => $storeId, 'code' => $code, 'name' => $code,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function map(string $sourceKey, int $warehouseId): void
    {
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Stores',
            'source_key' => $sourceKey, 'target_table' => 'warehouses',
            'scope_key' => 'global', 'target_id' => $warehouseId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
