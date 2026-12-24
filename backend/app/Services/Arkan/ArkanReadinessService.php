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
            'pdo_odbc' => extension_loaded('pdo_odbc'),
            'freetds_gnutls' => ArkanLegacyTlsOdbcConfig::isCapable(),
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

        $liveDetails = [
            'attempted' => false,
            'healthy' => false,
            'latency_ms' => null,
            'database' => null,
            'permissions' => ['select_catalog' => null, 'view_definition' => null, 'read_only_recommended' => null],
            'tables' => ['available' => [], 'missing' => []],
            'stock_view' => ['exists' => null, 'columns' => [], 'missing_columns' => []],
            'error_code' => null,
            'error_message' => null,
            'remediation' => null,
        ];

        if ($runLiveProbe) {
            $liveDetails = $this->executeLiveDiagnostics($connection, $mode, $hasCredentials, $drivers);
            $this->persistHealthState($env, $mode, $liveDetails);
            $healthState = $this->readHealthState($env);
        } elseif (($healthState['healthy'] ?? false) === true) {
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

        $queueOk = ($queueDriver === 'redis' && $redisRetry > 250)
            || ($queueDriver === 'database' && Schema::hasTable('jobs'))
            || $sharedCronApproved;

        $checks = [
            'php_drivers' => [
                'passed' => $mode === 'connector_api' ? ($drivers['curl'] && $drivers['openssl'] && $drivers['bcmath']) : (($drivers['pdo_sqlsrv'] || $drivers['freetds_gnutls']) && $drivers['openssl'] && $drivers['bcmath']),
                'details' => $drivers,
                'message' => $mode === 'direct_sql' && ! $drivers['pdo_sqlsrv'] && ! $drivers['freetds_gnutls']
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
            'effective_driver' => $mode === 'connector_api' ? 'connector_api' : ($this->directSql->lastEffectiveDriver() ?? ($drivers['pdo_sqlsrv'] ? 'pdo_sqlsrv' : ($drivers['freetds_gnutls'] ? 'pdo_odbc_gnutls' : 'unavailable'))),
            'legacy_tls_warning' => $this->directSql->lastUsedLegacyTls(),
            'connection_ok' => $connectionOk,
            'connection_blocker_code' => $liveDetails['error_code'],
            'connection_error' => $liveDetails['error_message'],
            'connection_remediation' => $liveDetails['remediation'],
            'last_successful_connection_at' => $healthState['last_success_at'] ?? null,
            'latency_ms' => $liveDetails['latency_ms'] ?? ($healthState['latency_ms'] ?? null),
            'score' => $passedCount,
            'total_checks' => count($checks),
            'checks' => $checks,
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
            'error_message' => null,
            'remediation' => null,
        ];

        if (! $hasCredentials) {
            $result['error_code'] = 'missing_credentials';
            $result['error_message'] = __('arkan_integration.err_missing_credentials');
            $result['remediation'] = __('arkan_integration.rem_missing_credentials');

            return $result;
        }

        if ($mode === 'direct_sql' && ! $drivers['pdo_sqlsrv'] && ! $drivers['freetds_gnutls']) {
            $result['error_code'] = 'missing_pdo_sqlsrv';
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
            [$code, $msg, $fix] = $this->classifyFailure($e, $mode);
            $result['error_code'] = $code;
            $result['error_message'] = $msg;
            $result['remediation'] = $fix;

            return $result;
        }
    }

    /** @return array{0:string,1:string,2:string} */
    private function classifyFailure(Throwable $e, string $mode): array
    {
        $raw = strtolower($e->getMessage());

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
        if (str_contains($raw, 'login failed') || str_contains($raw, '18456')) {
            return [
                'sql_auth_failed',
                __('arkan_integration.err_auth_failed'),
                __('arkan_integration.rem_auth_credentials'),
            ];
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
    private function persistHealthState(string $env, string $mode, array $details): void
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
        ];

        $convergence->save('connection.health.'.$env, $next);
    }
}
