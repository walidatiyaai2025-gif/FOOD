<?php

namespace Tests\Unit;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanManagedProductGuard;
use App\Services\Arkan\ArkanPostUpdateConvergenceService;
use App\Services\Arkan\ArkanSafeReadQueryExecutor;
use App\Services\Arkan\ArkanSystemDiagnosticService;
use App\Services\Arkan\ArkanUnicodeIntegrityService;
use App\Services\SchedulerRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

final class ArkanSafeReadQueryExecutorTest extends TestCase
{
    use RefreshDatabase;

    public function test_freetds_strategy_uses_direct_select_and_never_calls_prepare(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO
        {
            public array $queries = [];

            public int $prepareCalls = 0;

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->prepareCalls++;

                return parent::prepare($query, $options);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                $this->queries[] = $query;

                // Simulate SQL Server metadata/data result sets on SQLite stub
                if (str_contains($query, 'SELECT DB_NAME()')) {
                    return parent::query("SELECT 'Foodex' AS database_name, 1 AS query_ok");
                }
                if (str_contains($query, 'FROM sys.columns')) {
                    return parent::query("SELECT 'ID' AS name UNION ALL SELECT 'Name_Ar' UNION ALL SELECT 'UpdateDateTime'");
                }
                if (str_contains($query, 'FROM [dbo].[wh_Customers]')) {
                    return parent::query("SELECT 46 AS ID, 'Customer 46' AS Name_Ar");
                }
                if (str_contains($query, 'FROM [dbo].[wh_Items]')) {
                    return parent::query("SELECT 37686 AS ID, 'الميرا مستخلص كرفس 25 كجم' AS Name_Ar");
                }

                return parent::query('SELECT 1 AS ok');
            }
        };

        $executor = new ArkanSafeReadQueryExecutor;

        $probe = $executor->probeQueryCapability($pdo, ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS);
        $this->assertTrue($probe['healthy']);
        $this->assertTrue($probe['query_capability_verified']);

        $pageStmt = $executor->executeBoundedSelect($pdo, ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS, 'wh_Customers', ['ID', 'Name_Ar'], 'ID', 45, 50);
        $rows = $pageStmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame('46', (string) $rows[0]['ID']);

        $changes = $executor->fetchLiveChanges($pdo, ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS, 'wh_Customers', ['ID', 'UpdateDateTime'], ['UpdateDateTime'], 'ID', '2026-12-26T00:00:00Z');
        $this->assertNotEmpty($changes);

        $item = $executor->fetchRecordById($pdo, ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS, 'wh_Items', 'ID', 37686, ['ID', 'Name_Ar']);
        $this->assertSame('الميرا مستخلص كرفس 25 كجم', $item['Name_Ar'] ?? null);

        $this->assertSame(0, $pdo->prepareCalls, 'FreeTDS strategy must never call PDO::prepare()');
    }

    public function test_live_changes_uses_bigint_14_digit_literal_and_rejects_malformed_timestamps(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO
        {
            public array $queries = [];

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                $this->queries[] = $query;

                if (str_contains($query, 'FROM [dbo].[wh_Customers]')) {
                    return parent::query('SELECT 19643 AS ID, 20261226154227 AS InsertDateTime, 0 AS UpdateDateTime');
                }

                return parent::query('SELECT 1 AS ok');
            }
        };

        $executor = new ArkanSafeReadQueryExecutor;
        $rows = $executor->fetchLiveChanges(
            $pdo,
            ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS,
            'wh_Customers',
            ['ID', 'InsertDateTime', 'UpdateDateTime'],
            ['InsertDateTime', 'UpdateDateTime'],
            'ID',
            '20261226080953',
            100,
            ['InsertDateTime' => 'bigint', 'UpdateDateTime' => 'bigint'],
        );

        $this->assertCount(1, $rows);
        $this->assertSame('19643', (string) $rows[0]['ID']);
        $this->assertStringContainsString('[InsertDateTime] >= 20261226080953 OR [UpdateDateTime] >= 20261226080953', $pdo->queries[0]);
        $this->assertStringNotContainsString('2026-12-26', $pdo->queries[0]);

        $this->expectException(RuntimeException::class);
        $executor->fetchLiveChanges(
            $pdo,
            ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS,
            'wh_Customers',
            ['ID', 'InsertDateTime'],
            ['InsertDateTime'],
            'ID',
            '20261226080953; DROP TABLE wh_Customers;--',
        );
    }

    public function test_classifier_classifies_hy019_8115_arithmetic_overflow(): void
    {
        $hy019 = new PDOException('SQLSTATE[HY019]: [FreeTDS][SQL Server]Arithmetic overflow error converting expression to data type datetime (8115)');
        $hy019->errorInfo = ['HY019', 8115, 'Arithmetic overflow error converting expression to data type datetime'];
        $classified = ArkanConnectionFailureClassifier::classify($hy019);
        $this->assertSame(ArkanConnectionFailureClassifier::DRIVER_QUERY_COMPATIBILITY, $classified['category']);
        $this->assertFalse($classified['retryable']);
    }

    public function test_executor_rejects_unallowlisted_tables_and_malicious_inputs(): void
    {
        $executor = new ArkanSafeReadQueryExecutor;
        $pdo = new PDO('sqlite::memory:');

        $this->expectException(RuntimeException::class);
        $executor->executeBoundedSelect($pdo, ArkanSafeReadQueryExecutor::STRATEGY_ODBC_GNUTLS, 'users; DROP TABLE users;--', ['ID'], 'ID', 0, 10);
    }

    public function test_classifier_distinguishes_hy090_and_08001_tls_from_exception(): void
    {
        $hy090 = new PDOException('SQLSTATE[HY090]: Invalid string or buffer length');
        $hy090->errorInfo = ['HY090', 0, 'Invalid string or buffer length'];
        $classifiedHy090 = ArkanConnectionFailureClassifier::classify($hy090);
        $this->assertSame(ArkanConnectionFailureClassifier::DRIVER_QUERY_COMPATIBILITY, $classifiedHy090['category']);
        $this->assertFalse($classifiedHy090['retryable']);

        $tls08001 = new PDOException('SQLSTATE[08001]: [Microsoft][ODBC Driver 18 for SQL Server]SSL Provider: [error:0A000102:SSL routines::unsupported protocol]');
        $tls08001->errorInfo = ['08001', 0, 'SSL routines::unsupported protocol'];
        $classifiedTls = ArkanConnectionFailureClassifier::classify($tls08001);
        $this->assertSame(ArkanConnectionFailureClassifier::TLS, $classifiedTls['category']);
        $this->assertFalse($classifiedTls['retryable']);
    }

    public function test_arabic_repair_recovers_product_37686_from_live_source_when_preview_missing(): void
    {
        $now = now();
        $unitId = (int) (DB::table('units')->value('id') ?? DB::table('units')->insertGetId(['name' => 'Piece', 'code' => 'pc', 'created_at' => $now, 'updated_at' => $now]));
        $productId = DB::table('products')->insertGetId([
            'unit_id' => $unitId,
            'name' => '???? ?????? ???? 25 ???',
            'sku' => '37686',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Items',
            'source_key' => '37686',
            'target_table' => 'products',
            'target_id' => $productId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
        ]);

        $source = $this->createMock(ArkanDirectSqlSource::class);
        $source->method('fetchRecordById')->willReturn([
            'ID' => 37686,
            'Name_Ar' => 'الميرا مستخلص كرفس 25 كجم',
        ]);

        $repair = new ArkanArabicRepairService(new ArkanUnicodeIntegrityService, $source, app(ArkanIntegrationSettings::class));
        $dryRun = $repair->dryRun('production');
        $this->assertSame(1, $dryRun['checked']);
        $this->assertSame(1, $dryRun['resolvable']);
        $this->assertSame(0, $dryRun['unresolved']);

        $run = $repair->start('production', 1);
        $done = $repair->processNextBatch($run['id'], 50);
        $this->assertSame('completed', $done['status']);
        $this->assertSame(1, $done['repaired']);
        $this->assertSame('الميرا مستخلص كرفس 25 كجم', DB::table('products')->where('id', $productId)->value('name'));
    }

    public function test_scheduler_runtime_detects_stale_vanfoodex_cron_path(): void
    {
        $runtime = app(SchedulerRuntime::class);
        $result = $runtime->inspectCronPaths("* * * * * /opt/alt/php84/usr/bin/php /home/solscool/public_html/vanfoodex.50sols.com/backend/artisan schedule:run >/dev/null 2>&1\n");

        $this->assertTrue($result['available']);
        $this->assertTrue($result['stale_cron_detected']);
        $this->assertCount(1, $result['entries']);
        $this->assertTrue($result['entries'][0]['stale_path']);
    }

    public function test_post_update_convergence_preserves_settings_and_sets_one_minute_delta_polling(): void
    {
        $now = now();
        app(ArkanIntegrationSettings::class)->save([
            'enabled' => true,
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
        ]);

        $storeId = (int) (DB::table('stores')->value('id') ?? 1);
        DB::table('arkan_sync_schedules')->insert([
            [
                'environment' => 'production',
                'store_id' => $storeId,
                'domain' => 'customers',
                'mode' => 'apply',
                'interval_minutes' => 5,
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'environment' => 'production',
                'store_id' => $storeId,
                'domain' => 'products',
                'mode' => 'preview',
                'interval_minutes' => 5,
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $summary = app(ArkanPostUpdateConvergenceService::class)->converge();

        $this->assertSame(2, $summary['schedules_updated']);
        $this->assertSame(1, (int) DB::table('arkan_sync_schedules')->where('domain', 'customers')->value('interval_minutes'));
        $this->assertSame(1, (int) DB::table('arkan_sync_schedules')->where('domain', 'products')->value('interval_minutes'));
        $this->assertSame('arkancloud.com', app(ArkanIntegrationSettings::class)->connection('production')['host']);
    }

    public function test_managed_product_guard_enforces_field_level_arkan_ownership_and_b2c_isolation(): void
    {
        $now = now();
        $unitId = (int) (DB::table('units')->value('id') ?? DB::table('units')->insertGetId(['name' => 'Piece', 'code' => 'pc', 'created_at' => $now, 'updated_at' => $now]));
        $b2bProductId = DB::table('products')->insertGetId([
            'unit_id' => $unitId,
            'name' => 'Arkan Linked Product',
            'sku' => 'ARK-100',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $b2cProductId = DB::table('products')->insertGetId([
            'unit_id' => $unitId,
            'name' => 'Native B2C Product',
            'sku' => 'B2C-100',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Items',
            'source_key' => '100',
            'target_table' => 'products',
            'target_id' => $b2bProductId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $guard = app(ArkanManagedProductGuard::class);

        $b2bSummary = $guard->ownershipSummary('products', $b2bProductId);
        $this->assertTrue($b2bSummary['managed_by_arkan']);
        $this->assertSame('100', $b2bSummary['source_key']);

        // FOODEX-owned marketing field remains editable on linked B2B product
        $guard->assertFieldEditable('products', $b2bProductId, 'description');

        // Native B2C product remains completely editable
        $this->assertFalse($guard->ownershipSummary('products', $b2cProductId)['managed_by_arkan']);
        $guard->assertFieldEditable('products', $b2cProductId, 'price');

        // ARKAN-owned field is blocked on linked B2B product even during paused sync
        $this->expectException(ValidationException::class);
        $guard->assertFieldEditable('products', $b2bProductId, 'price');
    }

    public function test_managed_product_guard_blocks_arkan_linked_b2b_customer_credit_limit(): void
    {
        $now = now();
        $b2bCustomerId = (int) DB::table('b2b_customers')->insertGetId([
            'name' => 'Arkan B2B Customer',
            'phone' => '01000009999',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Customers',
            'source_key' => '19643',
            'target_table' => 'b2b_customers',
            'target_id' => $b2bCustomerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $guard = app(ArkanManagedProductGuard::class);
        $this->expectException(ValidationException::class);
        $guard->assertFieldEditable('b2b_customers', $b2bCustomerId, 'credit_limit');
    }

    public function test_safe_repair_converges_gates_and_pulls_future_schedule_when_real_source_trials_enabled(): void
    {
        $now = now();
        $storeId = (int) (DB::table('stores')->value('id') ?? 1);
        $admin = User::factory()->create(['is_active' => true, 'locale' => 'en']);
        $role = Role::query()->firstOrCreate(['code' => 'SUPER_ADMIN'], ['name' => 'Super Admin']);
        $admin->roles()->attach($role);
        $this->assertTrue($admin->fresh()->hasRole('SUPER_ADMIN'), 'admin should have SUPER_ADMIN role');
        $adminId = (int) $admin->getKey();

        app(ArkanIntegrationSettings::class)->save([
            'enabled' => true,
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
        ]);

        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials_approved' => true,
            'operational_reads_approved' => true,
            'scheduled_apply_approved' => false,
            'native_materialization_approved' => false,
            'runtime_authority_approved' => false,
            'shared_hosting_cron_approved' => true,
            'approved_by_id' => $adminId,
        ]);

        DB::table('arkan_sync_schedules')->insert([
            'environment' => 'production',
            'store_id' => $storeId,
            'domain' => 'products',
            'mode' => 'preview',
            'interval_minutes' => 5,
            'enabled' => true,
            'next_due_at' => $now->copy()->addMinutes(11),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        config([
            'arkan.env_overrides.allow_real_source_trials' => null,
            'arkan.env_overrides.allow_scheduled_apply' => null,
            'arkan.env_overrides.allow_native_materialization' => null,
        ]);
        $this->assertTrue(app(ArkanGateService::class)->allowsRealSourceTrials(), 'allowsRealSourceTrials should be true');
        $res = app(ArkanSystemDiagnosticService::class)->runSafeRepair('production', $adminId, 'post_update_convergence');

        $this->assertTrue($res['applied'][0]['scheduled_apply_promoted']);
        $gate = app(ArkanGateService::class)->state();
        $this->assertTrue($gate['scheduled_apply_approved']);
        $this->assertTrue($gate['native_materialization_approved']);
        $this->assertFalse($gate['runtime_authority_approved']);
        $this->assertSame('apply', DB::table('arkan_sync_schedules')->where('domain', 'products')->value('mode'));
        $this->assertSame(1, (int) DB::table('arkan_sync_schedules')->where('domain', 'products')->value('interval_minutes'));
    }

    public function test_convergence_never_fabricates_approval_or_overrides_revocation(): void
    {
        $now = now();
        $storeId = (int) (DB::table('stores')->value('id') ?? 1);
        app(ArkanIntegrationSettings::class)->save([
            'enabled' => true,
            'environment' => 'production',
            'mode' => 'direct_sql',
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
        ]);

        app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, [
            'real_source_trials_approved' => true,
            'scheduled_apply_approved' => false,
            'revoked_at' => $now->toIso8601String(),
            'approved_by_id' => 0,
        ]);

        DB::table('arkan_sync_schedules')->insert([
            'environment' => 'production',
            'store_id' => $storeId,
            'domain' => 'products',
            'mode' => 'preview',
            'interval_minutes' => 5,
            'enabled' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $summary = app(ArkanPostUpdateConvergenceService::class)->converge();
        $this->assertSame('completed', $summary['status']);
        $this->assertFalse($summary['scheduled_apply_promoted']);
        $gate = app(ArkanGateService::class)->state();
        $this->assertFalse($gate['scheduled_apply_approved']);
        $this->assertSame('preview', DB::table('arkan_sync_schedules')->where('domain', 'products')->value('mode'));
    }
}
