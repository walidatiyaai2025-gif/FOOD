<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanConvergence;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArkanProductionAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_preview_financial_pages_and_refresh_are_forbidden_without_approved_production_read_access(): void
    {
        $user = User::query()->create([
            'name' => 'Arkan Security Tester',
            'email' => 'arkan-security@example.test',
            'password' => 'password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', 'SUPER_ADMIN')->firstOrFail());

        $this->actingAs($user)->get(route('admin.arkan-integration.preview'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.arkan-integration.customer-ledger'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.arkan-integration.reconciliation'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.arkan-integration.preview.run'), [
            'environment' => 'production', 'table' => 'wh_Items',
        ])->assertForbidden();
    }

    public function test_disabled_production_connection_never_queues_outbound_customer_writes(): void
    {
        $scan = app(ArkanConvergence::class)->scanNativeCustomers();
        $this->assertSame(['disabled' => true, 'enqueued' => 0, 'writer_ready' => false], $scan);
        $this->assertDatabaseCount('arkan_customer_outbox', 0);
    }
}
