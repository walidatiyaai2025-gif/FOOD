<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanParityEngineService;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArkanParityRecoveryV139Test extends TestCase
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

    public function test_corrective_resync_enqueues_async_job_and_executes_via_orchestrator_tick(): void
    {
        $admin = $this->makeSuperAdmin();

        $res = $this->actingAs($admin)->postJson('/admin/settings/arkan/corrective-resync', [
            'resync_action' => 'execute',
            'environment' => 'production',
            'scope' => 'full',
        ]);

        $res->assertStatus(202)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'queued');

        $jobId = (string) $res->json('job_id');
        $this->assertNotSame('', $jobId);

        $this->actingAs($admin)
            ->getJson("/admin/settings/arkan/corrective-resync/{$jobId}")
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('ok', $tick['status']);
        $this->assertSame('completed', $tick['corrective_resync']['status'] ?? null);

        $this->actingAs($admin)
            ->getJson("/admin/settings/arkan/corrective-resync/{$jobId}")
            ->assertOk()
            ->assertJsonPath('status', 'completed');
    }

    public function test_reconciliation_traverses_beyond_250_records_and_exports_stock_and_price_discrepancies(): void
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

        $unitId = (int) (DB::table('units')->value('id')
            ?? DB::table('units')->insertGetId(['code' => 'PCS', 'name' => 'Piece', 'created_at' => now(), 'updated_at' => now()]));

        for ($i = 1; $i <= 265; $i++) {
            $product = Product::query()->create([
                'name' => "Arkan Parity Item {$i}",
                'sku' => "ARK-V139-{$i}",
                'unit_id' => $unitId,
                'is_active' => true,
            ]);

            DB::table('arkan_current_stock_preview')->insert([
                'environment' => 'production',
                'source_item_id' => 10000 + $i,
                'source_location_id' => 1,
                'is_car' => false,
                'quantity' => 12.000,
                'observed_at' => now('UTC'),
            ]);

            DB::table('store_products')->insert([
                'store_id' => $storeId,
                'product_id' => $product->id,
                'price' => 50.00,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            DB::table('arkan_price_observations')->insert([
                'product_id' => $product->id,
                'source_item_key' => (string) (10000 + $i),
                'package_number' => 1,
                'tier_number' => 5,
                'source_price' => 65.000,
                'sequence' => 1,
                'observed_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        $json = app(ArkanParityEngineService::class)->runReconciliation('production', 'full');

        $this->assertSame(265, (int) ($json['expected_and_actual_totals']['stock']['checked'] ?? 0));
        $this->assertSame(265, (int) ($json['expected_and_actual_totals']['prices']['checked'] ?? 0));
        $this->assertGreaterThan(50, count($json['discrepancies'] ?? []));

        $stockDiscrepancies = array_values(array_filter(
            $json['discrepancies'] ?? [],
            static fn (array $d): bool => ($d['domain'] ?? '') === 'stock',
        ));
        $priceDiscrepancies = array_values(array_filter(
            $json['discrepancies'] ?? [],
            static fn (array $d): bool => ($d['domain'] ?? '') === 'pricing',
        ));

        $this->assertCount(265, $stockDiscrepancies);
        $this->assertCount(265, $priceDiscrepancies);
        $this->assertSame('12', (string) $stockDiscrepancies[0]['expected_value']);
        $this->assertSame('unmapped_native_inventory', (string) $stockDiscrepancies[0]['actual_value']);
        $this->assertSame('65', (string) $priceDiscrepancies[0]['expected_value']);
        $this->assertSame('50', (string) $priceDiscrepancies[0]['actual_value']);
        $this->assertSame('-15', (string) $priceDiscrepancies[0]['difference']);
    }

    public function test_accounting_null_native_ledger_is_never_exported_as_blank_string(): void
    {
        $tierId = (int) (DB::table('b2b_price_tiers')->value('id')
            ?? DB::table('b2b_price_tiers')->insertGetId(['code' => 'STANDARD', 'name' => 'Standard', 'created_at' => now(), 'updated_at' => now()]));
        $legacyCustomerId = (int) DB::table('customers')->insertGetId([
            'type' => 'b2b',
            'name' => 'Missing Ledger Customer',
            'phone' => '01099990046',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $b2bId = DB::table('b2b_customers')->insertGetId([
            'legacy_customer_id' => $legacyCustomerId,
            'name' => 'Missing Ledger Customer',
            'phone' => '01099990046',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('arkan_import_links')->insert([
            'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
            'source_table' => 'wh_Customers',
            'source_key' => '4646',
            'scope_key' => 'global',
            'target_table' => 'b2b_customers',
            'target_id' => $b2bId,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('b2b_accounts')->insert([
            'customer_id' => $legacyCustomerId,
            'b2b_customer_id' => $b2bId,
            'price_tier_id' => $tierId,
            'company_name' => 'Missing Ledger Customer',
            'status' => 'active',
            'credit_limit' => 50000,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('arkan_preview_rows')->insert([
            'environment' => 'production',
            'source_table' => 'wh_Customers',
            'source_id' => 4646,
            'payload' => json_encode(['CustomerID' => 4646, 'CustomerName' => 'Missing Ledger Customer', 'CreditLimit' => 50000], JSON_THROW_ON_ERROR),
            'observed_at' => now('UTC'),
        ]);

        // Even when source transactions exist, if native ledger throws/returns null it should never be empty string.
        $json = app(ArkanParityEngineService::class)->runReconciliation('production', 'accounting');
        $this->assertNotSame('', (string) ($json['git_sha'] ?? ''));

        foreach (($json['discrepancies'] ?? []) as $d) {
            if (($d['domain'] ?? '') === 'accounting') {
                $this->assertNotSame('', (string) $d['actual_value']);
                $this->assertNotSame('', (string) $d['difference']);
            }
        }
    }
}
