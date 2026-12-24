<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanLegacyTlsOdbcConfig;
use App\Services\Arkan\ArkanReconciliationService;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use App\Services\Arkan\ArkanUnicodeIntegrityService;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArabicIntegrityAndReconciliationV136Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    private function makeSuperAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true, 'locale' => 'ar']);
        $user->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        return $user;
    }

    public function test_freetds_and_odbc_configs_enforce_utf8_client_charset(): void
    {
        $payloads = ArkanLegacyTlsOdbcConfig::buildConfigPayloads([
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
        ], '/usr/lib64/libtdsodbc.so');

        $this->assertStringContainsString('client charset = UTF-8', $payloads['freetds']);
        $this->assertStringContainsString('ClientCharset = UTF-8', $payloads['odbc']);
        $this->assertStringContainsString('tds version = 7.4', $payloads['freetds']);
    }

    public function test_unicode_integrity_detects_corruption_and_preserves_legitimate_text(): void
    {
        $unicode = app(ArkanUnicodeIntegrityService::class);

        $this->assertTrue($unicode->validateText('شركة الغذاء الكويتية ذ.م.م')['valid']);
        $this->assertTrue($unicode->validateText('شَرِكَةُ الأَغْذِيَةِ — Mixed 123 (OK)')['valid']);
        $this->assertTrue($unicode->validateText('Order note?')['valid']);

        $this->assertFalse($unicode->validateText('???? ????')['valid']);
        $this->assertFalse($unicode->validateText("Bad\u{FFFD}Text")['valid']);
        $this->assertFalse($unicode->validateText("\xFF\xFE")['valid']);
    }

    public function test_materializer_quarantines_lossy_arabic_corruption(): void
    {
        $materializer = app(ArkanAdditiveMaterializer::class);
        $result = $materializer->apply('customers', [[
            'ID' => 9001,
            'Name_Ar' => '???? ????',
            'Name_En' => '',
            'Mobile' => '96550009001',
        ]], 1);

        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(0, $result['created']);
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers',
            'source_key' => '9001',
            'reason' => 'unicode_lossy_corruption',
        ]);
    }

    public function test_arabic_repair_workflow_scans_backs_up_repairs_idempotently_and_preserves_records(): void
    {
        $admin = $this->makeSuperAdmin();
        $customerId = (int) DB::table('customers')->insertGetId([
            'user_id' => null,
            'type' => 'b2b',
            'name' => '???? ????',
            'phone' => '96550009002',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_import_links')->insert([
            'source_system' => ArkanAdditiveMaterializer::SOURCE_SYSTEM,
            'source_table' => 'wh_Customers',
            'source_key' => '9002',
            'target_table' => 'customers',
            'target_id' => $customerId,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_preview_rows')->insert([
            'environment' => 'production',
            'source_table' => 'wh_Customers',
            'source_id' => 9002,
            'payload' => json_encode(['ID' => 9002, 'Name_Ar' => 'شركة الخليج للأغذية'], JSON_UNESCAPED_UNICODE),
            'observed_at' => now(),
        ]);

        $repair = app(ArkanArabicRepairService::class);
        $scan = $repair->scan('production');
        $this->assertSame(1, $scan['total_corrupted']);

        $run = $repair->start('production', (int) $admin->getKey());
        $this->assertNotEmpty($run['backup_id']);
        $this->assertFileExists(storage_path('app/private/arkan-repair-backups/'.$run['backup_id'].'.json'));

        $after = $repair->processNextBatch($run['id'], 50);
        $this->assertSame('completed', $after['status']);
        $this->assertSame(1, $after['repaired']);
        $this->assertSame('شركة الخليج للأغذية', DB::table('customers')->where('id', $customerId)->value('name'));

        // Idempotency: second scan finds zero corrupted records
        $this->assertSame(0, $repair->scan('production')['total_corrupted']);

        // Data Integrity tab & report endpoint work cleanly
        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.index', ['tab' => 'data_integrity', 'environment' => 'production']))
            ->assertOk();
        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.arabic-repair.report', ['environment' => 'production']))
            ->assertOk();
    }

    public function test_reconciliation_page_renders_without_blocking_when_source_unavailable_and_enqueues_async(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.index', ['tab' => 'reconciliation', 'environment' => 'production']))
            ->assertOk();

        $enqueue = $this->actingAs($admin)
            ->postJson(route('admin.arkan-integration.reconcile-async'), ['environment' => 'production']);

        $enqueue->assertStatus(202)->assertJsonPath('ok', true)->assertJsonPath('status', 'queued');
        $jobId = (string) $enqueue->json('job_id');

        $this->actingAs($admin)
            ->getJson(route('admin.arkan-integration.reconcile-status', ['jobId' => $jobId]))
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        // Orchestrator processes queued reconciliation and persists snapshot
        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('ok', $tick['status']);

        $this->actingAs($admin)
            ->getJson(route('admin.arkan-integration.reconcile-status', ['jobId' => $jobId]))
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertNotNull(app(ArkanReconciliationService::class)->cachedReport('production'));

        // Mutual exclusion: when heavy lease is held, repair batch does not run concurrently
        $lock = Cache::lock(ArkanRuntimeOrchestrator::HEAVY_LEASE_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $run = app(ArkanArabicRepairService::class)->start('production', (int) $admin->getKey());
            $blocked = app(ArkanArabicRepairService::class)->processNextBatch($run['id'], 10);
            $this->assertSame('queued', $blocked['status']);
        } finally {
            $lock->release();
        }
    }
}
