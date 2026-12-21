<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanIntegrationSettings;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArkanDatabaseDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_discovery_tab_is_accessible_to_super_admin_and_export_is_locked_by_default(): void
    {
        $admin = $this->userWithRole('SUPER_ADMIN');
        $this->actingAs($admin)->get('/admin/settings/arkan?tab=discovery')
            ->assertOk()->assertSee('data-arkan-discovery', false);
        $this->actingAs($admin)->post('/admin/settings/arkan/discovery', ['environment' => 'local'])
            ->assertForbidden();
    }

    public function test_only_super_admin_can_export_database_discovery(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        $user = $this->userWithRole('B2B_ADMIN');
        $this->actingAs($user)->post('/admin/settings/arkan/discovery', ['environment' => 'local'])
            ->assertForbidden();
    }

    public function test_connector_report_download_is_metadata_only_and_does_not_expose_credentials(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        $admin = $this->userWithRole('SUPER_ADMIN');
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local',
            'mode' => 'connector_api',
            'host' => '',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => '',
            'endpoint' => 'https://arkan.example.test',
            'token' => 'private-connector-token',
        ]);

        Http::fake(['https://arkan.example.test/v1/discovery' => Http::response([
            'format' => 'foodex-arkan-discovery-v1',
            'database' => 'Foodex',
            'read_only' => true,
            'data_rows_included' => false,
            'tables' => [['schema' => 'dbo', 'name' => 'wh_Items', 'estimated_rows' => 12, 'columns' => [
                ['name' => 'ID', 'type' => 'int', 'primary_key' => true],
            ]]],
            'foreign_keys' => [],
            'indexes' => [],
        ])]);

        $response = $this->actingAs($admin)->post('/admin/settings/arkan/discovery', ['environment' => 'local']);
        $response->assertOk()->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('foodex-arkan-discovery-v1')->assertSee('wh_Items')
            ->assertDontSee('private-connector-token');
        Http::assertSentCount(1);
        Http::assertSent(static fn ($request): bool => $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer private-connector-token'));
    }

    public function test_connector_rejects_an_invalid_discovery_report(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        $admin = $this->userWithRole('SUPER_ADMIN');
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local',
            'mode' => 'connector_api',
            'host' => '',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => '',
            'endpoint' => 'https://arkan.example.test',
            'token' => 'private-connector-token',
        ]);
        Http::fake(['https://arkan.example.test/v1/discovery' => Http::response([
            'format' => 'foodex-arkan-discovery-v1',
            'database' => 'Foodex',
            'read_only' => false,
            'data_rows_included' => true,
            'tables' => [],
        ])]);
        $this->actingAs($admin)->post('/admin/settings/arkan/discovery', ['environment' => 'local'])
            ->assertRedirect(route('admin.arkan-integration.index', ['tab' => 'discovery']))
            ->assertSessionHas('arkan_error');
    }

    private function userWithRole(string $role): User
    {
        $user = User::query()->create([
            'name' => 'Arkan Discovery Test',
            'email' => strtolower($role).'@discovery.example.test',
            'password' => 'test-password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', $role)->firstOrFail());

        return $user;
    }
}
