<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanConnectorSource;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanImportWizardService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanReadinessService;
use App\Services\Arkan\ArkanRepresentativeScopeService;
use App\Services\WholesalePrincipal;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ArkanControlCenterV132Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_ten_tabs_render_in_arabic_and_english_for_super_admin_only(): void
    {
        config()->set('arkan.env_overrides', []);
        $admin = $this->makeUser('SUPER_ADMIN', 'en');
        $other = $this->makeUser('B2B_ADMIN', 'en');

        $tabs = ['overview', 'connection', 'wizard', 'schedules', 'reconciliation', 'customers', 'catalog', 'representatives', 'reports', 'advanced'];
        foreach ($tabs as $tab) {
            $this->actingAs($admin)
                ->get('/admin/settings/arkan?tab='.$tab)
                ->assertOk()
                ->assertSee('data-arkan-integration="p0"', false);
            $this->actingAs($other)
                ->get('/admin/settings/arkan?tab='.$tab)
                ->assertForbidden();
        }

        $admin->forceFill(['locale' => 'ar'])->save();
        $this->actingAs($admin)
            ->get('/admin/settings/arkan?tab=overview')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('نظرة عامة')
            ->assertSee('الاستيراد الأولي');
    }

    public function test_production_gate_unlocks_after_live_connector_readiness_and_respects_env_killswitch(): void
    {
        Http::fake([
            'https://arkan.test/api/v1/health' => Http::response(['ok' => true, 'database' => 'Foodex']),
            'https://arkan.test/api/v1/schema' => Http::response([
                'ok' => true,
                'tables' => array_map(
                    static fn (string $t): array => ['name' => $t, 'columns' => [['name' => 'ID', 'type' => 'int']]],
                    [...ArkanReadinessService::REQUIRED_TABLES, ArkanReadinessService::REQUIRED_STOCK_VIEW],
                ),
            ]),
        ]);

        config()->set('arkan.env_overrides', []);
        $admin = $this->makeUser('SUPER_ADMIN', 'en');
        $this->actingAs($admin)->put('/admin/settings/arkan', [
            'environment' => 'local',
            'mode' => 'connector_api',
            'port' => 443,
            'database' => 'Foodex',
            'endpoint' => 'https://arkan.test/api',
            'token' => 'secret-token-never-leaked',
            'enabled' => 1,
            'customers_enabled' => 1,
            'products_enabled' => 1,
            'stock_allocation_percent' => 75,
        ])->assertRedirect();

        $gate = app(ArkanGateService::class);
        $this->assertFalse($gate->allowsRealSourceTrials());

        $this->actingAs($admin)->post(route('admin.arkan-integration.gate'), [
            'gate_action' => 'update',
            'real_source_trials_approved' => 1,
            'scheduled_apply_approved' => 1,
            'runtime_authority_approved' => 1,
            'shared_hosting_cron_approved' => 1,
        ])->assertRedirect()->assertSessionHas('arkan_status');

        $this->assertTrue($gate->allowsRealSourceTrials());
        $this->assertTrue($gate->allowsScheduledApply());
        $this->assertTrue($gate->allowsRuntimeAuthority());
        $this->assertTrue($gate->allowsSharedHostingCron());

        // Emergency .env kill-switch must override DB approval immediately.
        config()->set('arkan.env_overrides.allow_real_source_trials', false);
        $this->assertFalse($gate->allowsRealSourceTrials());
        config()->set('arkan.env_overrides.allow_real_source_trials', null);

        $this->actingAs($admin)->post(route('admin.arkan-integration.gate'), [
            'gate_action' => 'revoke_all',
        ])->assertRedirect();
        $this->assertFalse($gate->allowsRealSourceTrials());
    }

    public function test_diagnostic_json_and_csv_reports_are_sanitized(): void
    {
        config()->set('arkan.env_overrides', []);
        $admin = $this->makeUser('SUPER_ADMIN', 'en');
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => 'secret-sql.internal.local',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'ro_arkan_user',
            'password' => 'super-secret-password-999',
            'enabled' => false,
            'stock_allocation_percent' => 75,
        ]);

        $jsonResp = $this->actingAs($admin)
            ->get(route('admin.arkan-integration.diagnostic-report', ['environment' => 'production', 'format' => 'json']))
            ->assertOk();
        $body = $jsonResp->getContent();
        $this->assertStringContainsString('foodex-arkan-diagnostic-report-v2', $body);
        $this->assertStringContainsString('wh_vw_ItemStock2Now', $body);
        $this->assertStringNotContainsString('super-secret-password-999', $body);
        $this->assertStringNotContainsString('secret-sql.internal.local', $body);
        $this->assertStringNotContainsString('ro_arkan_user', $body);

        $csvResp = $this->actingAs($admin)
            ->get(route('admin.arkan-integration.diagnostic-report', ['environment' => 'production', 'format' => 'csv']))
            ->assertOk();
        $this->assertStringContainsString('Entity Mapping', $csvResp->getContent());
        $this->assertStringNotContainsString('super-secret-password-999', $csvResp->getContent());
    }

    public function test_import_wizard_executes_preview_backup_additive_import_and_categories(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('arkan.env_overrides', []);
        $admin = $this->makeUser('SUPER_ADMIN', 'en');
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'channel' => 'b2b',
            'name' => 'Wizard B2B Catalog',
            'code' => 'WIZ-CAT',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'WIZ-BOX',
            'name' => 'Box',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('arkan_preview_rows')->insert([
            [
                'environment' => 'local',
                'source_table' => 'wh_ItemGroups',
                'source_id' => 10,
                'payload' => json_encode(['ID' => 10, 'Name_Ar' => 'مشروبات', 'Status' => 1]),
                'observed_at' => now(),
            ],
            [
                'environment' => 'local',
                'source_table' => 'wh_ItemSubGroups',
                'source_id' => 20,
                'payload' => json_encode(['ID' => 20, 'ParentID' => 10, 'Name_Ar' => 'عصائر', 'Status' => 1]),
                'observed_at' => now(),
            ],
        ]);

        $wizard = app(ArkanImportWizardService::class);
        $run = $wizard->startOrCreate('local', (int) $admin->getKey(), [
            'store_id' => $storeId,
            'catalog_id' => $catalogId,
            'unit_id' => $unitId,
        ]);
        $run = $wizard->executeStep($run['id'], 'data_preview');
        $this->assertSame(2, $run['total_records']);
        $run = $wizard->executeStep($run['id'], 'backup');
        $this->assertNotEmpty($run['backup_ref']);
        $run = $wizard->executeStep($run['id'], 'import');
        $this->assertSame('reconciliation', $run['current_step']);
        $run = $wizard->executeStep($run['id'], 'finish');
        $this->assertSame('completed', $run['status']);

        $this->assertDatabaseHas('categories', ['slug' => 'arkan-group-10', 'name' => 'مشروبات']);
        $this->assertDatabaseHas('categories', ['slug' => 'arkan-subgroup-20', 'name' => 'عصائر']);

        // Re-running category sync must be idempotent (linked, zero duplicates).
        $res = app(ArkanAdditiveMaterializer::class)->apply('categories', [
            ['ID' => 10, 'Name_Ar' => 'مشروبات', '_arkan_table' => 'wh_ItemGroups'],
        ], $storeId, $catalogId, $unitId);
        $this->assertSame(1, $res['linked']);
        $this->assertSame(0, $res['created']);
    }

    public function test_connector_supports_header_id_primary_key_pagination(): void
    {
        Http::fake([
            'https://arkan.test/api/v1/rows*' => Http::response([
                'ok' => true,
                'rows' => [
                    ['HeaderId' => 101, 'CustomerId' => 5, 'TransType' => 50, 'NetTotal' => 120.5],
                    ['HeaderId' => 102, 'CustomerId' => 6, 'TransType' => 50, 'NetTotal' => 88.0],
                ],
                'next_cursor' => 102,
            ]),
        ]);

        $page = app(ArkanConnectorSource::class)->page([
            'endpoint' => 'https://arkan.test/api',
            'token' => 'test-token',
        ], 'wh_TransHeader', 100, 2);

        $this->assertCount(2, $page['rows']);
        $this->assertSame(102, $page['next_cursor']);
    }

    public function test_representative_scope_isolates_customers_by_latest_assignment(): void
    {
        $repA = (int) DB::table('arkan_sales_representatives')->insertGetId([
            'source_system' => 'foodex_sqlserver', 'source_key' => '1', 'name' => 'Rep A', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $repB = (int) DB::table('arkan_sales_representatives')->insertGetId([
            'source_system' => 'foodex_sqlserver', 'source_key' => '2', 'name' => 'Rep B', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $cust1 = (int) DB::table('b2b_customers')->insertGetId(['name' => 'Buyer 1', 'created_at' => now(), 'updated_at' => now()]);
        $cust2 = (int) DB::table('b2b_customers')->insertGetId(['name' => 'Buyer 2', 'created_at' => now(), 'updated_at' => now()]);

        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_SalesReps', 'source_key' => '1',
            'target_table' => 'drivers', 'target_id' => 501, 'source_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('arkan_rep_assignment_events')->insert([
            ['b2b_customer_id' => $cust1, 'representative_id' => $repA, 'source_customer_key' => '100', 'sequence' => 1, 'reason' => 'init', 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['b2b_customer_id' => $cust2, 'representative_id' => $repB, 'source_customer_key' => '200', 'sequence' => 1, 'reason' => 'init', 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $scope = app(ArkanRepresentativeScopeService::class);
        $this->assertTrue($scope->canDriverAccessCustomer(501, $cust1));
        $this->assertFalse($scope->canDriverAccessCustomer(501, $cust2));

        // Reassign Buyer 1 to Rep B -> Rep A immediately loses access.
        DB::table('arkan_rep_assignment_events')->insert([
            'b2b_customer_id' => $cust1, 'representative_id' => $repB, 'source_customer_key' => '100', 'sequence' => 2, 'reason' => 'move', 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse($scope->canDriverAccessCustomer(501, $cust1));
    }

    private function makeUser(string $roleCode, string $locale): User
    {
        $user = User::query()->create([
            'name' => 'Test '.$roleCode,
            'email' => strtolower($roleCode).'-'.uniqid('', true).'@example.test',
            'password' => 'password',
            'locale' => $locale,
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', $roleCode)->firstOrFail());

        return $user;
    }
}
