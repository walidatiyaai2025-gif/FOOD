<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanLegacyTlsOdbcConfig;
use App\Services\Arkan\ArkanSyncCoordinator;
use App\Services\Arkan\ArkanSyncScheduleService;
use App\Services\WholesalePrincipal;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ArkanStabilizationV134Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_shared_hosting_cron_is_automatically_allowed_without_manual_toggle(): void
    {
        config()->set('arkan.env_overrides', []);
        $gate = app(ArkanGateService::class);
        $this->assertTrue($gate->allowsSharedHostingCron());

        // Web heartbeat without Redis must still return 0 (no inline sync in HTTP requests),
        // while actual Cron tick (`foodex:arkan-cron-tick`) is permitted when approved.
        config()->set('queue.default', 'sync');
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue(false));

        config()->set('arkan.env_overrides.allow_real_source_trials', false);
        $this->assertFalse($gate->allowsSharedHostingCron());
    }

    public function test_manual_sync_enqueues_non_blocking_run_and_records_classified_failure(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('queue.default', 'sync');

        $admin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'v134-admin@example.test',
            'password' => 'password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $admin->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local',
            'mode' => 'connector_api',
            'port' => 443,
            'database' => 'Foodex',
            'endpoint' => 'https://arkan.test/api',
            'token' => 'secret-token-never-exposed',
            'enabled' => true,
            'customers_enabled' => true,
            'stock_allocation_percent' => 75,
        ]);

        $storeId = app(WholesalePrincipal::class)->storeId();

        $this->actingAs($admin)
            ->post(route('admin.arkan-integration.sync'), [
                'environment' => 'local',
                'domain' => 'customers',
                'mode' => 'preview',
                'store_id' => $storeId,
            ])
            ->assertRedirect(route('admin.arkan-integration.index', ['tab' => 'reports']))
            ->assertSessionHas('arkan_sync', static fn (array $s): bool => ($s['status'] ?? '') === 'queued' && ! empty($s['run_id']));

        $queuedRun = DB::table('arkan_sync_runs')->where('status', 'queued')->first();
        $this->assertNotNull($queuedRun);

        Http::fake([
            'https://arkan.test/api/v1/health' => Http::response(['ok' => true, 'database' => 'Foodex']),
            'https://arkan.test/api/v1/rows*' => Http::response(['error' => 'timeout'], 504),
        ]);

        try {
            app(ArkanSyncCoordinator::class)->runQueued($queuedRun->id);
            $this->fail('Expected classified exception on 504');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('secret-token-never-exposed', $e->getMessage());
        }

        $failed = DB::table('arkan_sync_runs')->where('status', 'failed')->latest('updated_at')->first();
        $this->assertNotNull($failed);
        $this->assertNotSame('sync_failed', $failed->error_code);
        $summary = json_decode((string) $failed->summary, true);
        $this->assertArrayHasKey('failure', $summary);
        $this->assertNotEmpty($summary['failure']['correlation_id'] ?? null);
        $this->assertNotEmpty($summary['failure']['remediation_ar'] ?? null);
    }

    public function test_odbc_config_materializes_isolated_per_scope_without_credentials(): void
    {
        $baseDir = sys_get_temp_dir().'/foodex-odbc-test-'.bin2hex(random_bytes(4));
        $cfg = new ArkanLegacyTlsOdbcConfig;
        $paths = $cfg->materialize([
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'hidden_user',
            'password' => 'hidden_password',
        ], $baseDir, 'prod-abc123', '/usr/lib64/libtdsodbc.so');

        $this->assertFileExists($paths['freetds_conf']);
        $this->assertFileExists($paths['odbc_ini']);
        $this->assertFileExists($paths['gnutls_file']);
        $this->assertStringNotContainsString('hidden_user', (string) file_get_contents($paths['odbc_ini']));
        $this->assertStringNotContainsString('hidden_password', (string) file_get_contents($paths['freetds_conf']));

        foreach ([$paths['freetds_conf'], $paths['odbc_ini'], $paths['gnutls_file']] as $f) {
            @unlink($f);
        }
        @rmdir($baseDir);
    }

    public function test_live_tracking_includes_configurable_fallback_tile_url(): void
    {
        $admin = User::query()->create([
            'name' => 'Map Admin',
            'email' => 'v134-map@example.test',
            'password' => 'password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $admin->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        $this->actingAs($admin)
            ->get('/admin/driver-live-tracking')
            ->assertOk()
            ->assertSee('fallbackUrl', false)
            ->assertDontSee('tile.openstreetmap.org', false);
    }
}
