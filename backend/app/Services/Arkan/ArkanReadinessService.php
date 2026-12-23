<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Evaluates end-to-end runtime readiness for Arkan SQL Server or HTTPS Connector without exposing secrets.
 */
final class ArkanReadinessService
{
    public const REQUIRED_TABLES = [
        'wh_Customers',
        'wh_Items',
        'wh_ItemGroups',
        'wh_ItemSubGroups',
        'wh_PriceTypes',
        'wh_ItemBarCodes',
        'wh_CustomerItemsPrice',
        'wh_Stores',
        'wh_Cars',
        'wh_SalesReps',
        'wh_TransHeader',
        'wh_TransDetails',
        'wh_PrTrans',
    ];

    public const REQUIRED_STOCK_VIEW = 'wh_vw_ItemStock2Now';

    public const STOCK_VIEW_COLUMNS = ['ItemID', 'stocK', 'StoreId', 'IsCarTrans', 'StoreCode'];

    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly ArkanDirectSqlSource $directSql,
    ) {}

    /** @return array<string,mixed> */
    public function evaluate(?string $environment = null, bool $runLiveProbe = false): array
    {
        $snapshot = $this->settings->snapshot($environment);
        $env = $snapshot['environment'];
        $connection = $this->settings->connection($env);
        $mode = (string) ($connection['mode'] ?? 'direct_sql');
        $trustCert = (bool) ($connection['trust_server_certificate'] ?? false);

        $drivers = [
            'pdo_sqlsrv' => extension_loaded('pdo_sqlsrv'),
            'sqlsrv' => extension_loaded('sqlsrv'),
            'curl' => extension_loaded('curl'),
            'bcmath' => extension_loaded('bcmath'),
            'openssl' => extension_loaded('openssl'),
        ];

        $hasCredentials = $mode === 'connector_api'
            ? (trim((string) ($connection['endpoint'] ?? '')) !== '' && trim((string) ($connection['token'] ?? '')) !== '')
            : (trim((string) ($connection['host'] ?? '')) !== ''
                && trim((string) ($connection['username'] ?? '')) !== ''
                && trim((string) ($connection['password'] ?? '')) !== ''
                && trim((string) ($connection['database'] ?? '')) !== '');

        $healthState = $this->readHealthState($env);
        $schedulerState = $this->readSchedulerHeartbeat();
        $queueDriver = (string) config('queue.default', 'sync');
        $redisRetry = (int) config('queue.connections.redis.retry_after', 0);

        // #4454 W05: readiness recorded for different connection settings or
        // credentials is stale and must never unlock anything (fail-closed).
        $recordedFingerprint = isset($healthState['settings_fingerprint']) ? (string) $healthState['settings_fingerprint'] : null;
        $readinessStale = $healthState !== [] && ArkanReadinessFingerprint::isStale($recordedFingerprint, $connection);

        $liveDetails = [
            'attempted' => false,
            'healthy' => false,
            'latency_ms' => null,
            'database' => null,
            'permissions' => ['select_catalog' => null, 'view_definition' => null, 'read_only_recommended' => null],
            'tables' => ['available' => [], 'missing' => []],
            'stock_view' => ['exists' => null, 'columns' => [], 'missing_columns' => []],
            'error_code' => $readinessStale ? 'stale_readiness_settings_changed' : null,
            'error_category' => $healthState['last_error_category'] ?? null,
            'error_detail' => $healthState['last_error_detail'] ?? null,
            'error_message' => null,
            'remediation' => null,
        ];

        if ($runLiveProbe) {
            $liveDetails = $this->executeLiveDiagnostics($connection, $mode, $hasCredentials, $drivers);
            $this->persistHealthState($env, $mode, $liveDetails, ArkanReadinessFingerprint::of($connection));
            $healthState = $this->readHealthState($env);
            $readinessStale = false;
        } elseif (($healthState['healthy'] ?? false) === true && ! $readinessStale) {
            $liveDetails['healthy'] = true;
            $liveDetails['latency_ms'] = $healthState['latency_ms'] ?? null;
            $liveDetails['database'] = $healthState['database'] ?? null;
            $liveDetails['permissions'] = $healthState['permissions'] ?? $liveDetails['permissions'];
            $liveDetails['tables'] = $healthState['tables'] ?? $liveDetails['tables'];
            $liveDetails['stock_view'] = $healthState['stock_view'] ?? $liveDetails['stock_view'];
        }

        $localSchemaReady = Schema::hasTable('arkan_preview_rows')
            && Schema::hasTable('arkan_current_stock_preview')
            && Schema::hasTable('arkan_import_wizard_runs')
            && Schema::hasTable('arkan_customer_item_prices')
            && Schema::hasTable('arkan_sync_schedules');

        $connectionOk = $hasCredentials
            && ($liveDetails['healthy'] === true)
            && strcasecmp((string) ($liveDetails['database'] ?? $connection['database']), 'Foodex') === 0;

        $tablesOk = $liveDetails['healthy'] === true
            && ($liveDetails['tables']['missing'] ?? []) === []
            && ($liveDetails['stock_view']['exists'] ?? false) === true
            && ($liveDetails['stock_view']['missing_columns'] ?? []) === [];

        $sharedCronApproved = Schema::hasTable('arkan_convergence_state')
            && (bool) (json_decode((string) (DB::table('arkan_convergence_state')
                ->where('scope', ArkanGateService::SCOPE)
                ->value('state') ?: '{}'), true)['shared_hosting_cron_approved'] ?? false);

        // #4454 W02: identical routing rule to ArkanSyncScheduleService::dispatchDue().
        $queueRoute = ArkanCronFallbackPolicy::route($queueDriver, $redisRetry, $sharedCronApproved, Schema::hasTable('jobs'));
        $queueOk = $queueRoute !== null;

        $heartbeatAt = is_string($schedulerState['last_heartbeat_at'] ?? null) ? strtotime($schedulerState['last_heartbeat_at']) : false;
        $executionPolicy = ArkanCronFallbackPolicy::decide([
            'queue_connection' => $queueDriver,
            'cache_store' => (string) config('cache.default', 'file'),
            'jobs_table' => Schema::hasTable('jobs'),
            'cache_locks_table' => Schema::hasTable('cache_locks'),
            'last_heartbeat_age_seconds' => $heartbeatAt === false ? null : max(0, time() - $heartbeatAt),
        ]);
        $driverInventory = ArkanOdbcDriverInventory::detect();

        $checks = [
            'php_drivers' => [
                'passed' => $mode === 'connector_api' ? ($drivers['curl'] && $drivers['openssl'] && $drivers['bcmath']) : ($drivers['pdo_sqlsrv'] && $drivers['openssl'] && $drivers['bcmath']),
                'details' => $drivers,
                'message' => $mode === 'direct_sql' && ! $drivers['pdo_sqlsrv']
                    ? __('arkan_integration.check_driver_missing_cpanel')
                    : __('arkan_integration.check_drivers_ready'),
            ],
            'tls_configuration' => [
                'passed' => $mode === 'connector_api'
                    ? str_starts_with(strtolower((string) ($connection['endpoint'] ?? '')), 'https://') || app()->environment('local', 'testing')
                    : true,
                'warning' => $mode === 'direct_sql' && $trustCert ? __('arkan_integration.trust_server_certificate_warning') : null,
                'details' => ['mode' => $mode, 'trust_server_certificate' => $trustCert],
            ],
            'connectivity' => [
                'passed' => $connectionOk,
                'latency_ms' => $liveDetails['latency_ms'],
                'error_code' => $liveDetails['error_code'],
                'error_category' => $liveDetails['error_category'] ?? null,
                'message' => $connectionOk
                    ? __('arkan_integration.check_connected', ['ms' => $liveDetails['latency_ms'] ?? 0])
                    : ($liveDetails['error_message'] ?? __('arkan_integration.check_not_tested')),
                'remediation' => $liveDetails['remediation'],
            ],
            'authentication' => [
                'passed' => $connectionOk,
                'details' => ['credentials_configured' => $hasCredentials, 'mode' => $mode],
            ],
            'database_permissions' => [
                'passed' => $connectionOk && ($liveDetails['permissions']['select_catalog'] ?? true) !== false,
                'details' => $liveDetails['permissions'],
            ],
            'required_tables_and_views' => [
                'passed' => $tablesOk,
                'details' => [
                    'available_count' => count($liveDetails['tables']['available'] ?? []),
                    'missing_tables' => $liveDetails['tables']['missing'] ?? [],
                    'stock_view' => $liveDetails['stock_view'],
                ],
            ],
            'schema_compatibility' => [
                'passed' => $localSchemaReady,
                'details' => ['native_tables_present' => $localSchemaReady],
            ],
            'queue_availability' => [
                'passed' => $queueOk,
                'details' => [
                    'driver' => $queueDriver,
                    'redis_retry_after' => $redisRetry,
                    'shared_hosting_cron_fallback' => $sharedCronApproved,
                    'dispatch_route' => $queueRoute,
                    'execution_mode' => $executionPolicy['mode'],
                    'atomic_lock_store' => $executionPolicy['atomic_lock_store'],
                ],
            ],
            'scheduler_heartbeat' => [
                'passed' => (bool) ($schedulerState['healthy'] ?? false),
                'details' => $schedulerState,
            ],
        ];

        $passedCount = collect($checks)->where('passed', true)->count();

        return [
            'environment' => $env,
            'mode' => $mode,
            'connection_ok' => $connectionOk,
            'connection_blocker_code' => $liveDetails['error_code'],
            'connection_error' => $liveDetails['error_message'],
            'connection_remediation' => $liveDetails['remediation'],
            'last_successful_connection_at' => $healthState['last_success_at'] ?? null,
            'latency_ms' => $liveDetails['latency_ms'] ?? ($healthState['latency_ms'] ?? null),
            'score' => $passedCount,
            'total_checks' => count($checks),
            'checks' => $checks,
            'readiness_stale' => $readinessStale,
            'connection_diagnosis' => [
                'category' => $liveDetails['error_category'] ?? null,
                'detail' => $liveDetails['error_detail'] ?? null,
                'last_checked_at' => $healthState['last_checked_at'] ?? null,
                'driver_inventory' => $driverInventory,
                'execution_policy' => $executionPolicy,
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $connection
     * @param  array<string,bool>  $drivers
     * @return array<string,mixed>
     */
    private function executeLiveDiagnostics(array $connection, string $mode, bool $hasCredentials, array $drivers): array
    {
        $result = [
            'attempted' => true,
            'healthy' => false,
            'latency_ms' => null,
            'database' => null,
            'permissions' => ['select_catalog' => null, 'view_definition' => null, 'read_only_recommended' => null],
            'tables' => ['available' => [], 'missing' => self::REQUIRED_TABLES],
            'stock_view' => ['exists' => false, 'columns' => [], 'missing_columns' => self::STOCK_VIEW_COLUMNS],
            'error_code' => null,
            'error_category' => null,
            'error_detail' => null,
            'error_message' => null,
            'remediation' => null,
        ];

        if (! $hasCredentials) {
            $result['error_code'] = 'missing_credentials';
            $result['error_category'] = ArkanConnectionFailureClassifier::CONFIGURATION;
            $result['error_message'] = __('arkan_integration.err_missing_credentials');
            $result['remediation'] = __('arkan_integration.rem_missing_credentials');

            return $result;
        }

        if ($mode === 'direct_sql' && ! $drivers['pdo_sqlsrv']) {
            $result['error_code'] = 'missing_pdo_sqlsrv';
            $result['error_category'] = ArkanConnectionFailureClassifier::PHP_DRIVER_MISSING;
            $result['error_message'] = __('arkan_integration.err_missing_pdo_sqlsrv');
            $result['remediation'] = __('arkan_integration.rem_use_https_connector');

            return $result;
        }

        $start = hrtime(true);
        try {
            $adapter = $this->sources->for($connection);
            $probe = $adapter->probe($connection);
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
            $dbName = (string) ($probe['database'] ?? '');

            if (($probe['healthy'] ?? false) !== true || strcasecmp($dbName, 'Foodex') !== 0) {
                $result['latency_ms'] = $latencyMs;
                $result['database'] = $dbName;
                $result['error_code'] = 'database_identity_mismatch';
                $result['error_category'] = ArkanConnectionFailureClassifier::SCHEMA;
                $result['error_message'] = __('arkan_integration.err_database_mismatch', ['db' => $dbName ?: 'unknown']);
                $result['remediation'] = __('arkan_integration.rem_database_foodex');

                return $result;
            }

            $result['healthy'] = true;
            $result['latency_ms'] = $latencyMs;
            $result['database'] = $dbName;

            if ($mode === 'direct_sql') {
                $sqlMeta = $this->directSql->inspectReadiness($connection, self::REQUIRED_TABLES, self::REQUIRED_STOCK_VIEW, self::STOCK_VIEW_COLUMNS);
                $result['permissions'] = $sqlMeta['permissions'];
                $result['tables'] = $sqlMeta['tables'];
                $result['stock_view'] = $sqlMeta['stock_view'];
            } else {
                $schemaTables = $adapter->schema($connection);
                $found = array_map(static fn (array $t): string => $t['name'], $schemaTables);
                $result['permissions'] = ['select_catalog' => true, 'view_definition' => true, 'read_only_recommended' => true];
                $result['tables'] = [
                    'available' => $found,
                    'missing' => array_values(array_diff(self::REQUIRED_TABLES, $found)),
                ];
                $result['stock_view'] = [
                    'exists' => in_array(self::REQUIRED_STOCK_VIEW, $found, true),
                    'columns' => self::STOCK_VIEW_COLUMNS,
                    'missing_columns' => [],
                ];
            }

            return $result;
        } catch (Throwable $e) {
            $result['latency_ms'] = (int) round((hrtime(true) - $start) / 1_000_000);
            $diagnosis = ArkanConnectionFailureClassifier::classify($e->getMessage(), null, $this->knownSecrets($connection));
            [$code, $msg, $fix] = $this->classifyFailure($e, $mode, $diagnosis);
            $result['error_code'] = $code;
            $result['error_category'] = $diagnosis['category'];
            $result['error_detail'] = $diagnosis['detail'];
            $result['error_message'] = $msg;
            $result['remediation'] = $fix;

            return $result;
        }
    }

    /**
     * @param  array<string,mixed>  $connection
     * @return list<string>
     */
    private function knownSecrets(array $connection): array
    {
        $secrets = [];
        foreach (['password', 'token', 'username', 'host', 'endpoint'] as $key) {
            $value = trim((string) ($connection[$key] ?? ''));
            if ($value !== '') {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /**
     * @param  array{category:string,message_ar:string,message_en:string,remediation_ar:string,remediation_en:string}  $diagnosis
     * @return array{0:string,1:string,2:string}
     */
    private function classifyFailure(Throwable $e, string $mode, array $diagnosis): array
    {
        $raw = strtolower($e->getMessage());

        // #4454 W01/W03: a missing Microsoft ODBC driver is a host dependency,
        // never a credential or network problem.
        if ($diagnosis['category'] === ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING) {
            return $this->localizedDiagnosis('missing_ms_odbc_driver', $diagnosis);
        }
        if (str_contains($raw, 'pdo_sqlsrv') || str_contains($raw, 'could not find driver')) {
            return [
                'missing_pdo_sqlsrv',
                __('arkan_integration.err_missing_pdo_sqlsrv'),
                __('arkan_integration.rem_use_https_connector'),
            ];
        }
        if (str_contains($raw, 'certificate verify failed') || str_contains($raw, 'self signed certificate') || str_contains($raw, 'ssl provider')) {
            return [
                'tls_verification_failed',
                __('arkan_integration.err_tls_failed'),
                __('arkan_integration.rem_tls_trust_or_cert'),
            ];
        }
        if ($diagnosis['category'] === ArkanConnectionFailureClassifier::DNS) {
            return $this->localizedDiagnosis('dns_resolution_failed', $diagnosis);
        }
        if (str_contains($raw, 'login failed') || str_contains($raw, '18456')) {
            return [
                'sql_auth_failed',
                __('arkan_integration.err_auth_failed'),
                __('arkan_integration.rem_auth_credentials'),
            ];
        }
        if ($diagnosis['category'] === ArkanConnectionFailureClassifier::PERMISSION) {
            return $this->localizedDiagnosis('sql_permission_denied', $diagnosis);
        }
        if ($diagnosis['category'] === ArkanConnectionFailureClassifier::SCHEMA) {
            return $this->localizedDiagnosis('source_schema_missing', $diagnosis);
        }
        if (str_contains($raw, 'timeout') || str_contains($raw, 'timed out') || str_contains($raw, 'could not connect') || str_contains($raw, 'connection refused') || str_contains($raw, 'tcp provider')) {
            return [
                $mode === 'direct_sql' ? 'network_or_firewall_blocked' : 'connector_unreachable',
                $mode === 'direct_sql' ? __('arkan_integration.err_sql_network_timeout') : __('arkan_integration.err_connector_unreachable'),
                $mode === 'direct_sql' ? __('arkan_integration.rem_use_https_connector') : __('arkan_integration.rem_check_connector'),
            ];
        }
        if (str_contains($raw, 'https')) {
            return [
                'connector_https_required',
                __('arkan_integration.err_https_required'),
                __('arkan_integration.rem_https_required'),
            ];
        }

        return [
            'connection_failed',
            __('arkan_integration.connection_failed'),
            __('arkan_integration.remediation_check_connection'),
        ];
    }

    /**
     * @param  array{category:string,message_ar:string,message_en:string,remediation_ar:string,remediation_en:string}  $diagnosis
     * @return array{0:string,1:string,2:string}
     */
    private function localizedDiagnosis(string $code, array $diagnosis): array
    {
        $arabic = str_starts_with(app()->getLocale(), 'ar');

        return [
            $code,
            $arabic ? $diagnosis['message_ar'] : $diagnosis['message_en'],
            $arabic ? $diagnosis['remediation_ar'] : $diagnosis['remediation_en'],
        ];
    }

    /** @return array<string,mixed> */
    private function readSchedulerHeartbeat(): array
    {
        $lockFile = storage_path('app/system/scheduler-heartbeat.lock');
        $cronTime = is_file($lockFile) ? (int) trim((string) @file_get_contents($lockFile)) : 0;
        $convTimeRaw = Schema::hasTable('arkan_convergence_state')
            ? (app(ArkanConvergence::class)->state('scheduler.cron.heartbeat')['last_run_at'] ?? null)
            : null;
        $convTime = is_string($convTimeRaw) ? strtotime($convTimeRaw) : 0;
        $latestTs = max($cronTime, (int) $convTime);

        return [
            'healthy' => $latestTs > 0 && (time() - $latestTs) < 180,
            'last_heartbeat_at' => $latestTs > 0 ? gmdate('c', $latestTs) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function readHealthState(string $env): array
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return [];
        }

        return app(ArkanConvergence::class)->state('connection.health.'.$env);
    }

    /** @param array<string,mixed> $details */
    private function persistHealthState(string $env, string $mode, array $details, string $fingerprint): void
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return;
        }

        $convergence = app(ArkanConvergence::class);
        $prior = $convergence->state('connection.health.'.$env);
        $now = now('UTC')->toIso8601String();

        $next = [
            'environment' => $env,
            'mode' => $mode,
            'healthy' => (bool) ($details['healthy'] ?? false),
            'database' => $details['database'] ?? null,
            'latency_ms' => $details['latency_ms'] ?? null,
            'permissions' => $details['permissions'] ?? ($prior['permissions'] ?? []),
            'tables' => $details['tables'] ?? ($prior['tables'] ?? []),
            'stock_view' => $details['stock_view'] ?? ($prior['stock_view'] ?? []),
            'last_checked_at' => $now,
            'last_success_at' => ($details['healthy'] ?? false) ? $now : ($prior['last_success_at'] ?? null),
            'last_error_code' => $details['error_code'] ?? null,
            'last_error_category' => $details['error_category'] ?? null,
            'last_error_detail' => $details['error_detail'] ?? null,
            'settings_fingerprint' => $fingerprint,
        ];

        $convergence->save('connection.health.'.$env, $next);
    }
}
