<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use App\Services\DashboardCacheService;
use App\Services\MobileReleaseArtifactMirror;
use App\Services\PerformanceProfilerService;
use App\Services\SystemMapSettings;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ProductionStabilizationV135Test extends TestCase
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

    public function test_arkan_orchestrator_enforces_single_lease_and_recovers_stale_runs(): void
    {
        DB::table('arkan_sync_runs')->insert([
            'id' => 'stale-run-1',
            'environment' => 'production',
            'source_identity' => 'arkan_sql',
            'domain' => 'customers',
            'mode' => 'apply',
            'status' => 'running',
            'created_at' => now('UTC')->subMinutes(20),
            'updated_at' => now('UTC')->subMinutes(15),
        ]);

        $orchestrator = app(ArkanRuntimeOrchestrator::class);
        $recovered = $orchestrator->recoverStaleRuns(5);
        $this->assertSame(1, $recovered);

        $row = DB::table('arkan_sync_runs')->where('id', 'stale-run-1')->first();
        $this->assertSame('queued', $row->status);
        $this->assertSame('stale_lease_recovered', $row->error_code);

        $lock = Cache::lock(ArkanRuntimeOrchestrator::HEAVY_LEASE_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $tick = $orchestrator->tick();
            $this->assertSame('lease_held', $tick['status']);
        } finally {
            $lock->release();
        }
    }

    public function test_arkan_circuit_breaker_skips_auth_rejections_and_opens_on_network_failures(): void
    {
        $orchestrator = app(ArkanRuntimeOrchestrator::class);
        $orchestrator->recordSourceSuccess('production');

        $orchestrator->recordSourceFailure('production', isAuthFailure: true);
        $this->assertFalse($orchestrator->circuitState('production')['open']);

        $orchestrator->recordSourceFailure('production', isAuthFailure: false);
        $orchestrator->recordSourceFailure('production', isAuthFailure: false);
        $this->assertFalse($orchestrator->circuitState('production')['open']);

        $orchestrator->recordSourceFailure('production', isAuthFailure: false);
        $state = $orchestrator->circuitState('production');
        $this->assertTrue($state['open']);
        $this->assertGreaterThan(0, $state['retry_after_seconds']);

        $orchestrator->recordSourceSuccess('production');
        $this->assertFalse($orchestrator->circuitState('production')['open']);
    }

    public function test_arkan_page_loads_and_enqueues_async_probe_without_blocking(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)
            ->get(route('admin.arkan-integration.index'))
            ->assertOk();

        $enqueue = $this->actingAs($admin)
            ->postJson(route('admin.arkan-integration.probe-async'), ['environment' => 'production']);

        $enqueue->assertStatus(202)->assertJsonPath('ok', true)->assertJsonPath('status', 'queued');
        $jobId = (string) $enqueue->json('job_id');

        $this->actingAs($admin)
            ->getJson(route('admin.arkan-integration.probe-status', ['jobId' => $jobId]))
            ->assertOk()
            ->assertJsonPath('status', 'queued');
    }

    public function test_system_maps_settings_mask_keys_block_ssrf_and_support_marker_only_fallback(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)
            ->put(route('admin.system.maps.update'), [
                'enabled' => '1',
                'provider' => 'maptiler',
                'fallback_provider' => 'carto_light',
                'api_key' => 'secret-maptiler-token-123',
                'default_lat' => '29.3759',
                'default_lng' => '47.9774',
                'default_zoom' => '11',
                'max_zoom' => '19',
                'language' => 'en',
            ])
            ->assertRedirect(route('admin.system.maps.index'));

        $page = $this->actingAs($admin)->get(route('admin.system.maps.index'));
        $page->assertOk()->assertDontSee('secret-maptiler-token-123');

        // SSRF protection on custom localhost URL
        $maps = app(SystemMapSettings::class);
        $maps->save([
            'enabled' => true,
            'provider' => 'custom',
            'fallback_provider' => 'carto_light',
            'tile_url' => 'https://127.0.0.1/tiles/{z}/{x}/{y}.png',
            'attribution' => 'Test',
        ]);
        $testResult = $maps->testConnection();
        $this->assertFalse($testResult['ok']);

        // Marker-only mode
        $maps->save([
            'enabled' => true,
            'provider' => 'none',
            'fallback_provider' => 'none',
        ]);
        $payload = $maps->frontendPayload();
        $this->assertTrue($payload['markerOnly']);
        $this->assertSame('', $payload['url']);
    }

    public function test_performance_profiler_redacts_sql_literals_and_requires_super_admin(): void
    {
        $profiler = app(PerformanceProfilerService::class);
        $fp = $profiler->fingerprintSql("SELECT * FROM users WHERE email = 'secret@example.com' AND id = 42");
        $this->assertStringNotContainsString('secret@example.com', $fp);
        $this->assertStringNotContainsString('42', $fp);
        $this->assertStringContainsString('?', $fp);

        $profiler->recordSample('admin.dashboard', 'GET', 120.5, [
            ['fingerprint' => $fp, 'time_ms' => 65.2],
            ['fingerprint' => $fp, 'time_ms' => 12.1],
        ]);

        $regular = User::factory()->create(['is_active' => true]);
        $this->actingAs($regular)->get(route('admin.system.performance.index'))->assertForbidden();

        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->get(route('admin.system.performance.index'))->assertOk()->assertSee('admin.dashboard');
        $this->actingAs($admin)->get(route('admin.system.performance.export', ['format' => 'json']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8');
        $this->actingAs($admin)->get(route('admin.system.performance.export', ['format' => 'csv']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
    }

    public function test_dashboard_cache_isolates_scopes_and_invalidates_channels(): void
    {
        $cache = app(DashboardCacheService::class);
        $calls = 0;

        $first = $cache->remember('b2b', 'kpis', ['store_id' => 1, 'role' => 'admin'], 60, function () use (&$calls): int {
            $calls++;

            return 100;
        });
        $second = $cache->remember('b2b', 'kpis', ['store_id' => 1, 'role' => 'admin'], 60, function () use (&$calls): int {
            $calls++;

            return 200;
        });
        $otherStore = $cache->remember('b2b', 'kpis', ['store_id' => 2, 'role' => 'admin'], 60, function () use (&$calls): int {
            $calls++;

            return 300;
        });

        $this->assertSame(100, $first['data']);
        $this->assertTrue($second['cached']);
        $this->assertSame(100, $second['data']);
        $this->assertSame(300, $otherStore['data']);
        $this->assertSame(2, $calls);

        $cache->invalidateChannel('b2b');
        $afterInvalidation = $cache->remember('b2b', 'kpis', ['store_id' => 1, 'role' => 'admin'], 60, function () use (&$calls): int {
            $calls++;

            return 400;
        });
        $this->assertSame(400, $afterInvalidation['data']);
        $this->assertSame(3, $calls);
    }

    public function test_mobile_artifact_mirror_does_not_block_on_sync_queue_and_recovers_on_404(): void
    {
        config(['queue.default' => 'sync']);
        Http::fake([
            '*LATEST_RELEASE.json' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $mirror = app(MobileReleaseArtifactMirror::class);
        $version = $mirror->ensureScheduled('1.0.134');
        $this->assertSame('1.0.134', $version);

        // Should record failure cleanly without throwing in background Cron loop
        $processed = $mirror->syncPendingVersions();
        $this->assertSame([], $processed);
    }
}
