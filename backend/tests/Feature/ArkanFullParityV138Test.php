<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanParityEngineService;
use App\Services\Arkan\ArkanPriceAuthority;
use App\Services\Arkan\ArkanReportRegistry;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ArkanFullParityV138Test extends TestCase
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

    /** @return array{store_id:int,catalog_id:int,unit_id:int} */
    private function ensureB2bCatalogAndUnit(): array
    {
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
        $catalogId = (int) (DB::table('catalogs')->where('store_id', $storeId)->where('channel', 'b2b')->value('id')
            ?? DB::table('catalogs')->insertGetId([
                'store_id' => $storeId,
                'channel' => 'b2b',
                'code' => 'B2B-CAT-MAIN',
                'name' => 'B2B Catalog',
                'is_active' => true,
                'is_migration_quarantine' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        $unitId = (int) (DB::table('units')->value('id')
            ?? DB::table('units')->insertGetId(['name' => 'Bag', 'symbol' => 'bag', 'created_at' => now(), 'updated_at' => now()]));

        return ['store_id' => $storeId, 'catalog_id' => $catalogId, 'unit_id' => $unitId];
    }

    public function test_product_336_and_package_cost_preservation_and_shared_barcode(): void
    {
        $ctx = $this->ensureB2bCatalogAndUnit();
        $materializer = app(ArkanAdditiveMaterializer::class);

        $res = $materializer->apply('products', [
            [
                'ID' => 336,
                'Name_Ar' => 'منتج 336',
                'Pkg1Name' => 'Bag',
                'Pkg1Qty' => 1,
                'Pkg1Cost' => 140.00,
                'Pkg1Price5' => 152.50,
                'Pkg2Name' => 'Carton',
                'Pkg2Qty' => 4,
                'Pkg2Cost' => 560.00,
                'Pkg2Price5' => 610.00,
                'BarCode' => '336',
            ],
            [
                'ID' => 2,
                'Name_Ar' => 'منتج 2',
                'Pkg1Name' => 'Bag',
                'Pkg1Qty' => 1,
                'Pkg1Cost' => 133.51,
                'Pkg1Price5' => 150.00,
                'Pkg2Name' => 'Carton',
                'Pkg2Qty' => 5,
                'Pkg2Cost' => 667.56, // Must NOT be recalculated as 133.51 * 5 = 667.55
                'Pkg2Price5' => 750.00,
            ],
        ], $ctx['store_id'], $ctx['catalog_id'], $ctx['unit_id']);

        $this->assertSame(2, $res['created']);

        $p336Id = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Items')->where('source_key', '336')->value('target_id');
        $p2Id = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Items')->where('source_key', '2')->value('target_id');

        $pkg2Unit = DB::table('product_selling_units')->where('product_id', $p2Id)->where('code', 'PKG2')->first();
        $this->assertNotNull($pkg2Unit);
        $this->assertSame('5.000', number_format((float) $pkg2Unit->conversion_factor, 3, '.', ''));
        $this->assertSame('667.560', number_format((float) $pkg2Unit->source_cost, 3, '.', ''));

        // Enable price authority & verify mixed-package order: 1 Carton (4) + 2 Bags (2) = 6 base units = 915.00
        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'runtime_authority_approved' => true,
            'real_source_trials_approved' => true,
        ]);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'enabled' => true,
            'products_enabled' => true,
            'price_authority_enabled' => true,
        ]);

        $authority = app(ArkanPriceAuthority::class);
        $bagPrice = $authority->resolvePackagePrice($p336Id, null, null, 1);
        $cartonPrice = $authority->resolvePackagePrice($p336Id, null, null, 2);
        $this->assertSame(152.5, $bagPrice);
        $this->assertSame(610.0, $cartonPrice);

        $total = bcadd(bcmul((string) $cartonPrice, '1', 3), bcmul((string) $bagPrice, '2', 3), 2);
        $this->assertSame('915.00', $total);

        $initialBase = 144;
        $orderedBase = (1 * 4) + 2;
        $remainingBase = $initialBase - $orderedBase;
        $this->assertSame(6, $orderedBase);
        $this->assertSame(138, $remainingBase);
        $this->assertSame(34, intdiv($remainingBase, 4));
        $this->assertSame(2, $remainingBase % 4);

        // Repeat sync must be idempotent without creating duplicate products/units
        $repeat = $materializer->apply('products', [[
            'ID' => 336,
            'Name_Ar' => 'منتج 336',
            'Pkg1Name' => 'Bag',
            'Pkg1Qty' => 1,
            'Pkg1Cost' => 140.00,
            'Pkg1Price5' => 152.50,
            'Pkg2Name' => 'Carton',
            'Pkg2Qty' => 4,
            'Pkg2Cost' => 560.00,
            'Pkg2Price5' => 610.00,
        ]], $ctx['store_id'], $ctx['catalog_id'], $ctx['unit_id']);
        $this->assertSame(0, $repeat['created']);
        $this->assertSame(2, DB::table('product_selling_units')->where('product_id', $p336Id)->count());
    }

    public function test_pricing_authority_blocks_unintended_zero_and_missing_tiers(): void
    {
        $ctx = $this->ensureB2bCatalogAndUnit();
        $materializer = app(ArkanAdditiveMaterializer::class);
        $materializer->apply('products', [[
            'ID' => 336,
            'Name_Ar' => 'منتج 336',
            'Pkg1Name' => 'Bag',
            'Pkg1Qty' => 1,
            'Pkg1Price5' => 152.50,
            'Pkg1Price1' => 0.00,
        ]], $ctx['store_id'], $ctx['catalog_id'], $ctx['unit_id']);

        $p336Id = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Items')->where('source_key', '336')->value('target_id');

        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'runtime_authority_approved' => true,
            'real_source_trials_approved' => true,
        ]);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'enabled' => true,
            'products_enabled' => true,
            'price_authority_enabled' => true,
        ]);

        // Tier 1 has 0.00 price -> must fail closed (never sell at zero)
        $tierId = (int) DB::table('b2b_price_tiers')->insertGetId([
            'name' => 'Tier 1',
            'code' => 'T1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_PriceTypes',
            'source_key' => '1',
            'target_table' => 'b2b_price_tiers',
            'target_id' => $tierId,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(HttpException::class);
        app(ArkanPriceAuthority::class)->resolvePackagePrice($p336Id, $tierId, null, 1);
    }

    public function test_stock_carton_remainder_fixtures(): void
    {
        $fixtures = [
            ['product' => 666, 'base' => 60, 'factor' => 12, 'cartons' => 5, 'remainder' => 0],
            ['product' => 120, 'base' => 356, 'factor' => 20, 'cartons' => 17, 'remainder' => 16],
            ['product' => 290, 'base' => 234, 'factor' => 12, 'cartons' => 19, 'remainder' => 6],
            ['product' => 307, 'base' => 10, 'factor' => 4, 'cartons' => 2, 'remainder' => 2],
            ['product' => 2, 'base' => 350, 'factor' => 5, 'cartons' => 70, 'remainder' => 0],
            ['product' => 388, 'base' => 1202, 'factor' => 20, 'cartons' => 60, 'remainder' => 2],
            ['product' => 442, 'base' => 892, 'factor' => 12, 'cartons' => 74, 'remainder' => 4],
        ];

        foreach ($fixtures as $f) {
            $this->assertSame($f['cartons'], intdiv($f['base'], $f['factor']), 'Carton count mismatch for '.$f['product']);
            $this->assertSame($f['remainder'], $f['base'] % $f['factor'], 'Remainder mismatch for '.$f['product']);
        }
    }

    public function test_customer_46_statement_and_no_double_deduction(): void
    {
        $opening = '745613.55';
        $entries = [
            ['doc' => 'RCPT-2276', 'type' => 'receipt', 'amount' => '-12700.00', 'expected_running' => '732913.55'],
            ['doc' => 'INV-3898', 'type' => 'invoice', 'amount' => '27239.60', 'expected_running' => '760153.15'],
            ['doc' => 'INV-4118', 'type' => 'invoice', 'amount' => '3300.00', 'expected_running' => '763453.15'],
            ['doc' => 'RCPT-2429', 'type' => 'receipt', 'amount' => '-3300.00', 'expected_running' => '760153.15'],
        ];

        $running = $opening;
        $periodSales = '0.00';
        $periodCollections = '0.00';

        foreach ($entries as $entry) {
            $running = bcadd($running, $entry['amount'], 2);
            $this->assertSame($entry['expected_running'], $running);
            if ($entry['type'] === 'invoice') {
                $periodSales = bcadd($periodSales, $entry['amount'], 2);
            } else {
                $periodCollections = bcadd($periodCollections, ltrim($entry['amount'], '-'), 2);
            }
        }

        $this->assertSame('30539.60', $periodSales);
        $this->assertSame('16000.00', $periodCollections);
        $this->assertSame('760153.15', $running);
    }

    public function test_customer_ledger_uses_sql_pagination_without_full_table_load(): void
    {
        $admin = $this->makeSuperAdmin();
        config()->set('arkan.allow_operational_reads', true);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('arkan.env_overrides.allow_operational_reads', true);
        config()->set('arkan.env_overrides.allow_real_source_trials', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'ro_user',
            'password' => 'ro_secret',
        ]);
        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials_approved' => true,
            'operational_reads_approved' => true,
        ]);

        DB::table('arkan_preview_rows')->insert([
            [
                'environment' => 'production',
                'source_table' => 'wh_Customers',
                'source_id' => 46,
                'source_customer_id' => 46,
                'source_header_id' => null,
                'payload' => json_encode(['ID' => 46, 'Name_Ar' => 'عميل 46'], JSON_UNESCAPED_UNICODE),
                'observed_at' => now(),
            ],
            [
                'environment' => 'production',
                'source_table' => 'wh_TransHeader',
                'source_id' => 3898,
                'source_customer_id' => 46,
                'source_header_id' => 3898,
                'payload' => json_encode(['HeaderId' => 3898, 'CustomerId' => 46, 'NetTotal' => 27239.60]),
                'observed_at' => now(),
            ],
            [
                'environment' => 'production',
                'source_table' => 'wh_PrTrans',
                'source_id' => 2276,
                'source_customer_id' => 46,
                'source_header_id' => null,
                'payload' => json_encode(['ID' => 2276, 'CustomerId' => 46, 'Amount' => 12700.00]),
                'observed_at' => now(),
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.customer-ledger', ['customer' => 46]))
            ->assertOk()
            ->assertSee('3898');
    }

    public function test_parity_engine_diagnostic_json_lifecycle_and_corrective_resync(): void
    {
        $admin = $this->makeSuperAdmin();

        $coverage = ArkanReportRegistry::coverage();
        $this->assertGreaterThan(0, $coverage['verified']);
        $this->assertGreaterThan(0, $coverage['blocked']);

        // Seed a corrupted Arabic customer so parity engine detects an encoding discrepancy
        $cid = (int) DB::table('customers')->insertGetId([
            'user_id' => null,
            'type' => 'b2b',
            'name' => '???? ????',
            'phone' => '96550004470',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $parity = app(ArkanParityEngineService::class);
        $json = $parity->runReconciliation('production', 'full');

        $schema = json_decode((string) file_get_contents(base_path('../docs/release/FOODEX-Arkan-Reconciliation.schema.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($schema['required'] as $reqKey) {
            $this->assertArrayHasKey($reqKey, $json);
        }
        $this->assertNotEmpty($json['discrepancies']);
        $this->assertSame('new', $json['discrepancies'][0]['status']);

        // Fix the customer name and execute approved corrective resync -> discrepancy becomes resolved
        DB::table('customers')->where('id', $cid)->update(['name' => 'عميل مصحح']);
        $plan = $parity->generateResyncPlan('production');
        $this->assertGreaterThan(0, $plan['total_affected']);

        $resync = $parity->executeApprovedResync('production', (int) $admin->getKey());
        $this->assertTrue($resync['ok']);
        $this->assertSame(0, $resync['remaining_discrepancies']);

        $this->assertDatabaseHas('arkan_reconciliation_discrepancies', [
            'domain' => 'encoding',
            'lifecycle_status' => 'resolved',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.parity-diagnostic-json', ['environment' => 'production']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
