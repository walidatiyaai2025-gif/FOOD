<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

final class ArkanGoLiveV142Test extends TestCase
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

    public function test_hy090_is_classified_as_non_retryable_driver_query_compatibility(): void
    {
        $classified = ArkanConnectionFailureClassifier::classify(
            'SQLSTATE[HY090]: Invalid string or buffer length: [FreeTDS][SQL Server]Invalid string or buffer length (SQLExecute[0] at ext/pdo_odbc/odbc_stmt.c:325)',
        );

        $this->assertSame(ArkanConnectionFailureClassifier::DRIVER_QUERY_COMPATIBILITY, $classified['category']);
        $this->assertSame('HY090', $classified['sqlstate']);
        $this->assertSame('driver', $classified['layer']);
        $this->assertFalse($classified['retryable']);
    }

    public function test_odbc_gnutls_page_path_uses_typed_literal_queries_without_sql_execute_param_binding(): void
    {
        $pdo = $this->createMock(PDO::class);
        $metaStmt = $this->createMock(\PDOStatement::class);
        $metaStmt->method('fetchAll')->willReturn(['ID', 'Code', 'Name_Ar']);

        $pageStmt = $this->createMock(\PDOStatement::class);
        $pageStmt->method('fetchAll')->willReturn([
            ['ID' => 10, 'Code' => 'C-10', 'Name_Ar' => 'عميل أركان'],
        ]);

        // Ensure prepare() is NEVER called on pdo_odbc_gnutls (which triggers HY090 in FreeTDS),
        // and query() receives allowlisted table + integer cursor.
        $pdo->expects($this->never())->method('prepare');
        $pdo->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls($metaStmt, $pageStmt);

        $source = new class($pdo) extends ArkanDirectSqlSource
        {
            public function __construct(private readonly PDO $mockPdo) {}

            protected function connect(array $connection): PDO
            {
                $prop = new ReflectionProperty(ArkanDirectSqlSource::class, 'lastEffectiveDriver');
                $prop->setAccessible(true);
                $prop->setValue($this, ArkanDirectSqlSource::STRATEGY_ODBC_GNUTLS);

                return $this->mockPdo;
            }
        };

        $res = $source->page(['host' => 'arkancloud.com', 'database' => 'Foodex'], 'wh_Customers', 0, 50);
        $this->assertCount(1, $res['rows']);
        $this->assertSame('عميل أركان', $res['rows'][0]['Name_Ar']);
        $this->assertNull($res['next_cursor']);
    }

    public function test_go_live_center_and_cli_runtime_probe_and_export_work(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)
            ->get('/admin/settings/arkan/diagnostics?tab=go_live')
            ->assertOk()
            ->assertSee('G01')
            ->assertSee('G20');

        $cliEnqueue = $this->actingAs($admin)->postJson('/admin/settings/arkan/diagnostics/cli-runtime-test', [
            'environment' => 'production',
        ]);
        $cliEnqueue->assertStatus(202)->assertJsonPath('status', 'queued');
        $jobId = (string) $cliEnqueue->json('job_id');

        $tick = app(ArkanRuntimeOrchestrator::class)->tick();
        $this->assertSame('completed', $tick['diagnostics']['status'] ?? null);

        $this->actingAs($admin)
            ->getJson("/admin/settings/arkan/diagnostics/status/{$jobId}")
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $goLiveRes = $this->actingAs($admin)->get('/admin/settings/arkan/diagnostics/go-live-export?environment=production');
        $goLiveRes->assertOk();
        $json = json_decode((string) $goLiveRes->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('1.0.142', $json['schema_version']);
        $this->assertCount(20, $json['gates']);
        $this->assertNotSame('LIVE — VERIFIED', $json['overall_state']);
        $this->assertTrue(method_exists(ArkanDirectSqlSource::class, 'page'));
        $this->assertTrue((new ReflectionMethod(ArkanDirectSqlSource::class, 'connect'))->isProtected());
    }
}
