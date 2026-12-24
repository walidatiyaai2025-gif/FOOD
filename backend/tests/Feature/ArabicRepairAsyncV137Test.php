<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArabicRepairAsyncV137Test extends TestCase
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

    public function test_data_integrity_tab_uses_cached_scan_and_async_action_avoids_sync_batch(): void
    {
        $admin = $this->makeSuperAdmin();
        config(['queue.default' => 'sync']);

        // Seed 120 corrupted customers + clean preview rows
        for ($i = 1; $i <= 120; $i++) {
            $cid = (int) DB::table('customers')->insertGetId([
                'user_id' => null,
                'type' => 'b2b',
                'name' => '???? ???? '.$i,
                'phone' => '9655111'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('arkan_import_links')->insert([
                'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
                'source_table' => 'wh_Customers',
                'source_key' => (string) (80000 + $i),
                'target_table' => 'customers',
                'target_id' => $cid,
                'scope_key' => 'global',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('arkan_preview_rows')->insert([
                'environment' => 'production',
                'source_table' => 'wh_Customers',
                'source_id' => 80000 + $i,
                'payload' => json_encode(['ID' => 80000 + $i, 'Name_Ar' => 'عميل عربي '.$i], JSON_UNESCAPED_UNICODE),
                'observed_at' => now(),
            ]);
        }

        // Initial page render must NOT execute synchronous full scan
        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.index', ['tab' => 'data_integrity', 'environment' => 'production']))
            ->assertOk();
        $this->assertNull(app(ArkanArabicRepairService::class)->cachedScan('production'));

        // Queue async scan & verify orchestrator completes it
        $this->actingAs($admin)
            ->post(route('admin.arkan-integration.arabic-repair'), [
                'environment' => 'production',
                'repair_action' => 'scan',
            ])
            ->assertRedirect();

        app(ArkanRuntimeOrchestrator::class)->tick();
        $cachedScan = app(ArkanArabicRepairService::class)->cachedScan('production');
        $this->assertNotNull($cachedScan);
        $this->assertSame(120, $cachedScan['total_corrupted']);

        // Start repair (creates backup + queued run, does NOT mutate all 120 rows in HTTP)
        $this->actingAs($admin)
            ->post(route('admin.arkan-integration.arabic-repair'), [
                'environment' => 'production',
                'repair_action' => 'start',
            ])
            ->assertRedirect();

        $run = app(ArkanArabicRepairService::class)->latestRun('production');
        $this->assertNotNull($run);
        $this->assertSame('queued', $run['status']);

        // Repeated start returns same run without creating duplicates
        $this->actingAs($admin)
            ->post(route('admin.arkan-integration.arabic-repair'), [
                'environment' => 'production',
                'repair_action' => 'start',
            ])
            ->assertRedirect();
        $this->assertSame($run['id'], app(ArkanArabicRepairService::class)->latestRun('production')['id']);

        // Automatic Cron orchestrator ticks advance batches to completion without browser open
        for ($tick = 0; $tick < 4; $tick++) {
            app(ArkanRuntimeOrchestrator::class)->tick();
        }

        $done = app(ArkanArabicRepairService::class)->latestRun('production');
        $this->assertSame('completed', $done['status']);
        $this->assertSame(120, $done['repaired']);
        $this->assertSame(0, $done['remaining']);
    }

    public function test_mutation_throttle_and_readonly_status_endpoint_are_separated(): void
    {
        $admin = $this->makeSuperAdmin();

        // Read-only status endpoint allows >10 requests/min (limit 60,1)
        for ($i = 0; $i < 12; $i++) {
            $this->actingAs($admin)
                ->getJson(route('admin.arkan-integration.arabic-repair.status', ['environment' => 'production']))
                ->assertOk()
                ->assertJsonPath('ok', true);
        }

        // Mutation endpoint enforces throttle:10,1 and returns 429 with Retry-After after 10 requests
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($admin)
                ->post(route('admin.arkan-integration.arabic-repair'), [
                    'environment' => 'production',
                    'repair_action' => 'scan',
                ])
                ->assertRedirect();
        }

        $throttled = $this->actingAs($admin)
            ->post(route('admin.arkan-integration.arabic-repair'), [
                'environment' => 'production',
                'repair_action' => 'scan',
            ]);
        $throttled->assertStatus(429);
        $this->assertNotEmpty($throttled->headers->get('Retry-After'));

        // Status polling still succeeds even after mutation endpoint hits 429
        $this->actingAs($admin)
            ->getJson(route('admin.arkan-integration.arabic-repair.status', ['environment' => 'production']))
            ->assertOk();
    }
}
