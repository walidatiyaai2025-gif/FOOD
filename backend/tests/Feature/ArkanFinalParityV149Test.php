<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanCurrentStockSync;
use App\Services\Arkan\ArkanDiagnosticReportService;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanOperationalSync;
use App\Services\Arkan\ArkanParityEngineService;
use App\Services\Arkan\ArkanPostUpdateConvergenceService;
use App\Services\Arkan\ArkanReconciliationService;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArkanFinalParityV149Test extends TestCase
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

    public function test_corrective_resync_resolves_pricing_including_zero_and_missing_store_products_and_preserves_stock_reservations(): void
    {
        $admin = $this->makeSuperAdmin();
        $b2bTypeId = (int) DB::table('store_types')->where('code', 'B2B')->value('id');
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $b2bTypeId,
            'name' => 'B2B Arkan Store',
            'code' => 'B2B-ARKAN-149',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'code' => 'CAT-B2B-149',
            'name' => 'B2B Main',
            'channel' => 'b2b',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->value('id');
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $storeId,
            'code' => 'WH-17',
            'name' => 'Main Warehouse 17',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Product 1: mismatched price (87.5 vs 152.5, like ItemID 35338)
        $p1 = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
            'sku' => 'FDX-35338',
            'name' => 'Item 35338',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('store_products')->insert([
            'store_id' => $storeId,
            'product_id' => $p1,
            'price' => 87.500,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Product 2: zero source price (0 vs 872, like ItemID 37615)
        $p2 = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
            'sku' => 'FDX-37615',
            'name' => 'Item 37615',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('store_products')->insert([
            'store_id' => $storeId,
            'product_id' => $p2,
            'price' => 872.000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Product 3: missing store_products row (like ItemID 37553)
        $p3 = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
            'sku' => 'FDX-37553',
            'name' => 'Item 37553',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([['35338', $p1, 152.500], ['37615', $p2, 0.000], ['37553', $p3, 18.000]] as [$srcKey, $pid, $price]) {
            DB::table('arkan_import_links')->insert([
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Items',
                'source_key' => $srcKey,
                'target_table' => 'products',
                'target_id' => $pid,
                'scope_key' => 'global',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('arkan_price_observations')->insert([
                'sequence' => 1,
                'source_item_key' => $srcKey,
                'product_id' => $pid,
                'package_number' => 1,
                'tier_number' => 5,
                'source_price' => $price,
                'observed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Warehouse link & stock preview with active reservation
        DB::table('arkan_import_links')->insert([
            'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
            'source_table' => 'wh_Stores',
            'source_key' => '17',
            'target_table' => 'warehouses',
            'target_id' => $warehouseId,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventories')->insert([
            'product_id' => $p1,
            'warehouse_id' => $warehouseId,
            'quantity' => 550.000,
            'reserved_quantity' => 12.000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('arkan_current_stock_preview')->insert([
            'environment' => 'production',
            'source_item_id' => 35338,
            'source_location_id' => 17,
            'is_car' => 0,
            'quantity' => 1235.000,
            'source_location_code' => '17',
            'observed_at' => now(),
        ]);

        $res = app(ArkanParityEngineService::class)->executeApprovedResync('production', (int) $admin->getKey());

        $this->assertTrue($res['ok']);
        $this->assertSame(3, $res['prices_corrected']);
        $this->assertSame(1, $res['stock_corrected']);
        $this->assertEquals(152.500, (float) DB::table('store_products')->where('product_id', $p1)->value('price'));
        $this->assertEquals(0.000, (float) DB::table('store_products')->where('product_id', $p2)->value('price'));
        $this->assertEquals(18.000, (float) DB::table('store_products')->where('product_id', $p3)->value('price'));

        // Physical stock updated, reservation preserved
        $inv = DB::table('inventories')->where('product_id', $p1)->where('warehouse_id', $warehouseId)->first();
        $this->assertEquals(1235.000, (float) $inv->quantity);
        $this->assertEquals(12.000, (float) $inv->reserved_quantity);
        $this->assertSame(0, $res['remaining_discrepancies']);
    }

    public function test_corrective_resync_deduplicates_double_counted_opening_balance_and_syncs_credit_limit(): void
    {
        $admin = $this->makeSuperAdmin();
        $b2bTypeId = (int) DB::table('store_types')->where('code', 'B2B')->value('id');
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $b2bTypeId,
            'name' => 'B2B Ledger Store',
            'code' => 'B2B-LEDGER-149',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = (int) $admin->getKey();
        $legacyCustomerId = (int) DB::table('customers')->insertGetId([
            'name' => 'Arkan Customer 66',
            'type' => 'b2b',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $b2bCustomerId = (int) DB::table('b2b_customers')->insertGetId([
            'legacy_customer_id' => $legacyCustomerId,
            'name' => 'Arkan Customer 66',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('b2b_accounts')->insert([
            'customer_id' => $legacyCustomerId,
            'b2b_customer_id' => $b2bCustomerId,
            'company_name' => 'Arkan Customer 66',
            'credit_limit' => 1000.000,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
            'source_table' => 'wh_Customers',
            'source_key' => '66',
            'target_table' => 'b2b_customers',
            'target_id' => $b2bCustomerId,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Source customer has CreditLimit=5000 and one invoice NetTotal=500, Paid=0 => source_balance = -500
        DB::table('arkan_preview_rows')->insert([
            [
                'environment' => 'production',
                'source_table' => 'wh_Customers',
                'source_id' => 66,
                'payload' => json_encode(['ID' => 66, 'CreditLimit' => 5000]),
                'observed_at' => now(),
            ],
            [
                'environment' => 'production',
                'source_table' => 'wh_TransHeader',
                'source_id' => 9001,
                'payload' => json_encode(['HeaderId' => 9001, 'CustomerId' => 66, 'TransType' => 3, 'Status' => 1, 'NetTotal' => 500, 'Paid' => 0]),
                'observed_at' => now(),
            ],
        ]);

        // Native has invoice 500 + double-counted opening_balance -1000 => native_balance = -1500
        $orderId = (int) DB::table('orders')->insertGetId([
            'store_id' => $storeId,
            'customer_id' => $legacyCustomerId,
            'b2b_customer_id' => $b2bCustomerId,
            'order_number' => 'FDX-ORDER-3-9001',
            'channel' => 'b2b',
            'status' => 'completed',
            'currency' => 'EGP',
            'subtotal' => 500,
            'grand_total' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $platformCustId = (int) DB::table('platform_customers')->insertGetId([
            'legacy_customer_id' => $legacyCustomerId,
            'name' => 'Arkan Customer 66',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('invoices')->insert([
            'store_id' => $storeId,
            'order_id' => $orderId,
            'customer_id' => $legacyCustomerId,
            'b2b_customer_id' => $b2bCustomerId,
            'platform_customer_id' => $platformCustId,
            'invoice_number' => 'FDX-INVOICE-3-9001',
            'status' => 'issued',
            'currency' => 'EGP',
            'total' => 500,
            'issued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('customer_account_ledger_entries')->insert([
            [
                'b2b_customer_id' => $b2bCustomerId,
                'store_id' => $storeId,
                'entry_type' => 'opening_balance',
                'reference' => 'OPEN-66',
                'debit' => 1000,
                'credit' => 0,
                'currency' => 'EGP',
                'actor_user_id' => $userId,
                'source' => 'legacy_opening',
                'occurred_at' => now()->subDay(),
                'created_at' => now()->subDay(),
            ],
            [
                'b2b_customer_id' => $b2bCustomerId,
                'store_id' => $storeId,
                'entry_type' => 'payment',
                'reference' => 'FDX-PR-7001',
                'debit' => 0,
                'credit' => 0,
                'currency' => 'EGP',
                'actor_user_id' => $userId,
                'source' => 'legacy_foodex_finance',
                'occurred_at' => now(),
                'created_at' => now(),
            ],
        ]);

        $res = app(ArkanParityEngineService::class)->executeApprovedResync('production', $userId, false, 'accounting');

        $this->assertSame(1, $res['ledger_deduped']);
        $this->assertSame(1, $res['credit_limits_synced']);
        $this->assertSame(0, $res['remaining_discrepancies']);
        $this->assertEquals(5000.000, (float) DB::table('b2b_accounts')->where('b2b_customer_id', $b2bCustomerId)->value('credit_limit'));
    }

    public function test_post_update_convergence_queues_corrective_resync_and_cron_tick_executes_it(): void
    {
        $summary = app(ArkanPostUpdateConvergenceService::class)->converge();

        $this->assertSame('completed', $summary['status']);
        $this->assertNotEmpty($summary['corrective_resync_job_id']);

        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('ok', $tick['status']);
        $this->assertIsArray($tick['corrective_resync']);
        $this->assertSame('completed', $tick['corrective_resync']['status']);
    }

    public function test_current_stock_sync_accepts_car_location_resolved_to_1_and_rejects_ambiguous_minus_1(): void
    {
        $admin = $this->makeSuperAdmin();
        $b2bTypeId = (int) DB::table('store_types')->where('code', 'B2B')->value('id');
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $b2bTypeId,
            'name' => 'B2B Stock Sync Store',
            'code' => 'B2B-STOCK-149',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'code' => 'CAT-STOCK-149',
            'name' => 'B2B Stock',
            'channel' => 'b2b',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->value('id');
        $productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
            'sku' => 'FDX-32297',
            'name' => 'Item 32297',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $carWarehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $storeId,
            'code' => 'CAR-10118',
            'name' => 'Van 10118',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_import_links')->insert([
            [
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Items',
                'source_key' => '32297',
                'target_table' => 'products',
                'target_id' => $productId,
                'scope_key' => 'global',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Cars',
                'source_key' => '10118',
                'target_table' => 'warehouses',
                'target_id' => $carWarehouseId,
                'scope_key' => 'global',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('inventories')->insert([
            'product_id' => $productId,
            'warehouse_id' => $carWarehouseId,
            'quantity' => 0.000,
            'reserved_quantity' => 5.000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Enable production read + scheduled apply under Super Admin gate
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'enabled' => true,
            'products_enabled' => true,
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
        ]);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'enabled' => true,
            'products_enabled' => true,
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
        ]);
        app(ArkanConvergence::class)->save('operational.control', ['enabled' => true, 'paused' => false]);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('arkan.allow_operational_reads', true);
        config()->set('arkan.allow_native_materialization', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials' => true,
            'operational_reads' => true,
            'scheduled_apply' => true,
            'native_materialization' => true,
            'approved_by' => (int) $admin->getKey(),
            'approved_at' => now('UTC')->toIso8601String(),
        ]);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('arkan.allow_operational_reads', true);
        config()->set('arkan.allow_scheduled_apply', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials' => true,
            'operational_reads' => true,
            'scheduled_apply' => true,
            'native_materialization' => true,
            'approved_by' => (int) $admin->getKey(),
            'approved_at' => now('UTC')->toIso8601String(),
        ]);

        // 1) Car location resolved via wh_Cars (IsCarTrans=1 even when raw view had 0)
        $this->app->instance(ArkanDirectSqlSource::class, new class extends ArkanDirectSqlSource
        {
            public function currentStockSnapshot(array $connection): array
            {
                return [
                    ['ItemID' => 32297, 'CurrentStock' => 48, 'StoreId' => 10118, 'IsCarTrans' => 1, 'StoreCode' => 'VAN-10118'],
                ];
            }
        });

        $state = app(ArkanCurrentStockSync::class)->run();
        $this->assertSame(1, $state['mapped_count']);
        $this->assertSame(0, $state['unmapped_count']);
        $this->assertSame(0, $state['namespace_fallback_count']);
        $this->assertSame(1, $state['native_stock_applied']);

        $inv = DB::table('inventories')->where('product_id', $productId)->where('warehouse_id', $carWarehouseId)->first();
        $this->assertEquals(48.000, (float) $inv->quantity);
        $this->assertEquals(5.000, (float) $inv->reserved_quantity);

        // 2) Ambiguous or unknown location (IsCarTrans=-1) must be rejected
        $this->app->instance(ArkanDirectSqlSource::class, new class extends ArkanDirectSqlSource
        {
            public function currentStockSnapshot(array $connection): array
            {
                return [
                    ['ItemID' => 32297, 'CurrentStock' => 10, 'StoreId' => 99999, 'IsCarTrans' => -1, 'StoreCode' => 'AMBIG'],
                ];
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous or unknown stock location mapping');
        app(ArkanCurrentStockSync::class)->run();
    }

    public function test_stock_refresh_invalidates_reconciliation_snapshot_and_exports_share_run_id_and_totals(): void
    {
        $parity = app(ArkanParityEngineService::class);
        $reconciler = app(ArkanReconciliationService::class);

        // Prime cached snapshot and convergence state
        $reconciler->buildReport('production');
        $this->assertNotNull($reconciler->cachedReport('production'));

        // Invalidate must clear both cache and arkan_convergence_state snapshot
        $reconciler->invalidateCache('production');
        $this->assertNull($reconciler->cachedReport('production'));

        // Completed run stores consistent run_id and active discrepancy counts across JSON & CSV
        $json = $parity->runReconciliation('production', 'full');
        $diag = app(ArkanDiagnosticReportService::class)->build('production');
        $csv = app(ArkanDiagnosticReportService::class)->toCsv('production');

        $this->assertSame($json['run_id'], $diag['reconciliation_run_id']);
        $this->assertSame($json['active_discrepancies_count'], $diag['active_discrepancies_count']);
        $this->assertStringContainsString('run_id='.$json['run_id'], $csv);
        $this->assertStringContainsString('active_discrepancies='.$json['active_discrepancies_count'], $csv);
    }

    public function test_mapping_metadata_streaming_and_stale_resync_recovery_stay_within_512mb(): void
    {
        $admin = $this->makeSuperAdmin();
        // Seed 2,500 legacy_import_mappings with bulky metadata JSON blobs
        $rows = [];
        $now = now();
        $pad = str_repeat('X', 2048);
        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = [
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_TransHeader',
                'source_key' => (string) (50000 + $i),
                'target_table' => 'invoices',
                'target_id' => $i,
                'source_hash' => hash('sha256', (string) $i),
                'metadata' => json_encode(['source' => ['Status' => 1, 'NetTotal' => 100.5, 'Paid' => 50, 'Notes' => $pad]]),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('legacy_import_mappings')->insert($chunk);
        }

        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'enabled' => true,
            'products_enabled' => true,
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'read_only',
            'password' => 'secret-pw',
        ]);
        app(ArkanConvergence::class)->save('operational.control', ['enabled' => true, 'paused' => false]);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('arkan.allow_operational_reads', true);
        config()->set('arkan.allow_native_materialization', true);
        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials' => true,
            'operational_reads' => true,
            'scheduled_apply' => true,
            'native_materialization' => true,
            'approved_by' => (int) $admin->getKey(),
            'approved_at' => now('UTC')->toIso8601String(),
        ]);
        app(ArkanConvergence::class)->save('operational.snapshot.wh_TransHeader', ['complete_at' => $now->toIso8601String()]);
        app(ArkanConvergence::class)->save('operational.snapshot.wh_TransDetails', ['complete_at' => $now->toIso8601String()]);
        app(ArkanConvergence::class)->save('operational.snapshot.wh_PrTrans', ['complete_at' => $now->toIso8601String()]);

        $beforeMem = memory_get_usage(true);
        $health = app(ArkanOperationalSync::class)->seed();
        $deltaMb = (memory_get_usage(true) - $beforeMem) / (1024 * 1024);

        $this->assertIsArray($health);
        $this->assertLessThan(64, $deltaMb);

        // Mark convergence completed for current version (as in installed v149 prior to OOM tick)
        app(ArkanConvergence::class)->save('post_update.convergence', [
            'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: '1.0.149',
            'status' => 'completed',
        ]);

        // Simulate a stale `running` corrective resync job after fatal OOM termination
        $staleId = 'b52beff6-9ab8-4576-bacf-af355d8b3db4';
        $stalePayload = [
            'id' => $staleId,
            'environment' => 'production',
            'action' => 'execute',
            'scope' => 'full',
            'attempt' => 1,
            'actor_id' => (int) $admin->getKey(),
            'status' => 'running',
            'queued_at' => now('UTC')->subMinutes(10)->toIso8601String(),
            'started_at' => now('UTC')->subMinutes(8)->toIso8601String(),
            'completed_at' => null,
            'result' => null,
            'error' => null,
        ];
        Cache::put("arkan.resync_job.{$staleId}", $stalePayload, now()->addHours(6));
        Cache::put('arkan.resync_latest.production', $stalePayload, now()->addHours(6));

        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('ok', $tick['status']);

        $recovered = app(ArkanParityEngineService::class)->resyncJobStatus($staleId);
        $this->assertSame('failed', $recovered['status']);
        $this->assertSame('stale_process_terminated_recovered', $recovered['error']);
        $this->assertNotEmpty($recovered['retried_as']);

        $retried = app(ArkanParityEngineService::class)->resyncJobStatus($recovered['retried_as']);
        $this->assertSame('completed', $retried['status']);
    }
}
