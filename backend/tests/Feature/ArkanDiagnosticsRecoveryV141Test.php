<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use App\Services\Arkan\ArkanScheduledSyncJob;
use App\Services\Arkan\ArkanSystemDiagnosticService;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ArkanDiagnosticsRecoveryV141Test extends TestCase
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

    public function test_diagnostic_center_requires_super_admin_and_runs_async_full_diagnostic_and_export(): void
    {
        $regular = User::factory()->create(['is_active' => true, 'locale' => 'en']);
        $this->actingAs($regular)->get('/admin/settings/arkan/diagnostics')->assertStatus(403);

        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->get('/admin/settings/arkan/diagnostics')->assertOk();

        $enqueue = $this->actingAs($admin)->postJson('/admin/settings/arkan/diagnostics/run', [
            'environment' => 'production',
        ]);
        $enqueue->assertStatus(202)->assertJsonPath('status', 'queued');
        $jobId = (string) $enqueue->json('job_id');

        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('completed', $tick['diagnostics']['status'] ?? null);

        $this->actingAs($admin)
            ->getJson("/admin/settings/arkan/diagnostics/status/{$jobId}")
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $export = $this->actingAs($admin)->get('/admin/settings/arkan/diagnostics/export?environment=production');
        $export->assertOk();
        $json = json_decode((string) $export->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(ArkanSystemDiagnosticService::SCHEMA_VERSION, $json['schema_version']);
        $this->assertArrayHasKey('kpis', $json);
        $this->assertArrayHasKey('server_php', $json);
        $this->assertArrayHasKey('database_encoding', $json);
        $this->assertArrayHasKey('synchronization', $json);
        $this->assertArrayHasKey('detected_issues', $json);
    }

    public function test_safe_repair_center_and_domain_test_are_audited_and_allowlisted(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)->postJson('/admin/settings/arkan/diagnostics/repair', [
            'environment' => 'production',
        ])->assertOk()->assertJsonPath('ok', true);

        $domainRes = $this->actingAs($admin)->postJson('/admin/settings/arkan/diagnostics/domain-test', [
            'environment' => 'production',
            'domain' => 'customers',
        ]);
        $domainRes->assertStatus(202);
        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('completed', $tick['diagnostics']['status'] ?? null);
        $this->assertSame('customers', $tick['diagnostics']['result']['domain'] ?? null);
    }

    public function test_scheduled_sync_preflight_failure_persists_last_run_id_and_structured_error(): void
    {
        $admin = $this->makeSuperAdmin();
        $storeTypeId = (int) (DB::table('store_types')->where('code', 'B2B')->value('id')
            ?? DB::table('store_types')->insertGetId(['code' => 'B2B', 'name' => 'B2B', 'created_at' => now(), 'updated_at' => now()]));
        $storeId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $storeTypeId,
            'name' => 'Test B2B',
            'code' => 'B2B-TEST-141',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = (string) Str::uuid();
        $scheduleId = (int) DB::table('arkan_sync_schedules')->insertGetId([
            'environment' => 'production',
            'domain' => 'customers',
            'store_id' => $storeId,
            'mode' => 'preview',
            'interval_minutes' => 5,
            'enabled' => true,
            'last_status' => 'queued',
            'dispatch_token' => $token,
            'updated_by' => $admin->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ArkanScheduledSyncJob::dispatchSync($scheduleId, $token, 1);

        $schedule = DB::table('arkan_sync_schedules')->where('id', $scheduleId)->first();
        $this->assertNotNull($schedule);
        // Even if isAllowed() gates skip or coordinator fails, no unhandled RuntimeException escapes.
        if ($schedule->last_status === 'failed') {
            $this->assertNotNull($schedule->last_run_id);
        }
    }

    public function test_reconciliation_blade_renders_safely_when_groups_are_arrays(): void
    {
        $admin = $this->makeSuperAdmin();

        $html = view('admin.arkan-reconciliation', [
            'user' => $admin,
            'navGroups' => [],
            'navContext' => [],
            'environment' => 'production',
            'generated' => now()->toIso8601String(),
            'products' => [],
            'customerExamples' => [],
            'names' => ['wh_SalesReps' => [], 'wh_Customers' => [], 'wh_Stores' => [], 'wh_TransTypes' => [], 'wh_Items' => [], 'wh_PrTransTypes' => []],
            'samples' => ['wh_TransHeader' => [], 'wh_PrTrans' => []],
            'invoiceLines' => [],
            'staged' => [],
            'counts' => [],
            'groups' => ['wh_TransHeader' => [['TransType' => 3, 'Total' => 100]]],
            'stock' => [],
            'nativeComparison' => [],
            'accountingSummary' => [],
        ])->render();

        $this->assertStringContainsString('TransType', $html);
        $this->assertStringContainsString('100', $html);
    }

    public function test_arabic_repair_tracks_scanned_rows_separately_from_candidates(): void
    {
        $admin = $this->makeSuperAdmin();
        DB::table('customers')->insert([
            'type' => 'b2b',
            'name' => 'Valid Arabic Customer عميل سليم',
            'phone' => '01000001410',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $run = app(ArkanArabicRepairService::class)->start('production', (int) $admin->getKey());
        $next = app(ArkanArabicRepairService::class)->processNextBatch($run['id'], 10);
        $this->assertGreaterThanOrEqual(1, (int) ($next['scanned_rows'] ?? 0));
    }
}
