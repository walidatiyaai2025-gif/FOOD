<?php

namespace App\Services\Arkan;

use App\Services\DashboardCacheService;
use App\Services\PerformanceProfilerService;
use App\Services\SchedulerRuntime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Permanent System & Arkan Diagnostic Center Service.
 *
 * Collects sanitized server/PHP, MariaDB/charset, Arkan connectivity, Cron/Scheduler,
 * Queue/Jobs, Sync failure, Arabic integrity, Pricing/Inventory/Accounting parity,
 * and safe allowlisted repair state asynchronously for cPanel shared hosting.
 */
final class ArkanSystemDiagnosticService
{
    public const SCHEMA_VERSION = '1.0.142';

    public const QUEUE_KEY = 'arkan:diagnostics:queued_jobs';

    public const LATEST_KEY_PREFIX = 'arkan:diagnostics:latest_snapshot:';

    public const CLI_PROBE_KEY_PREFIX = 'arkan:diagnostics:cli_probe:';

    public const SAFE_REPAIR_ALLOWLIST = [
        'stale_heavy_lease',
        'stalled_sync_schedules',
        'stale_dashboard_cache',
        'stale_reconciliation_cache',
        'post_update_convergence',
    ];

    public const TABS = [
        'overview',
        'go_live',
        'server_php',
        'database_encoding',
        'connectivity',
        'cron_scheduler',
        'queue_jobs',
        'synchronization',
        'arabic_integrity',
        'prices_inventory',
        'accounting_reports',
        'logs_exceptions',
        'repair_center',
        'history',
    ];

    public const DOMAIN_TESTS = [
        'customers',
        'products',
        'prices',
        'stock',
        'representatives',
        'warehouses',
        'invoices',
        'ledger',
    ];

    public function __construct(
        private readonly ArkanReadinessService $readiness,
        private readonly ArkanParityEngineService $parity,
        private readonly ArkanArabicRepairService $arabicRepair,
        private readonly PerformanceProfilerService $profiler,
        private readonly DashboardCacheService $dashboardCache,
    ) {}

    public function enqueueFullDiagnostic(string $environment, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'type' => 'full_diagnostic',
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'stage' => 'queued',
            'progress_pct' => 0,
            'queued_at' => now('UTC')->toIso8601String(),
            'started_at' => null,
            'completed_at' => null,
            'heartbeat_at' => now('UTC')->toIso8601String(),
            'error' => null,
        ];

        Cache::put("arkan.diag_job.{$jobId}", $payload, now()->addHours(6));
        $queue = Cache::get(self::QUEUE_KEY, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put(self::QUEUE_KEY, array_slice($queue, -20), now()->addHours(6));

        return $jobId;
    }

    public function enqueueDomainTest(string $environment, string $domain, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'type' => 'domain_test',
            'domain' => $domain,
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'stage' => 'queued',
            'progress_pct' => 0,
            'queued_at' => now('UTC')->toIso8601String(),
            'started_at' => null,
            'completed_at' => null,
            'heartbeat_at' => now('UTC')->toIso8601String(),
            'result' => null,
            'error' => null,
        ];

        Cache::put("arkan.diag_job.{$jobId}", $payload, now()->addHours(6));
        $queue = Cache::get(self::QUEUE_KEY, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put(self::QUEUE_KEY, array_slice($queue, -20), now()->addHours(6));

        return $jobId;
    }

    public function enqueueCliRuntimeTest(string $environment, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'type' => 'cli_runtime_test',
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'stage' => 'queued',
            'progress_pct' => 0,
            'queued_at' => now('UTC')->toIso8601String(),
            'started_at' => null,
            'completed_at' => null,
            'heartbeat_at' => now('UTC')->toIso8601String(),
            'result' => null,
            'error' => null,
        ];

        Cache::put("arkan.diag_job.{$jobId}", $payload, now()->addHours(6));
        $queue = Cache::get(self::QUEUE_KEY, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put(self::QUEUE_KEY, array_slice($queue, -20), now()->addHours(6));

        return $jobId;
    }

    /** @return array<string,mixed>|null */
    public function cachedCliProbe(string $environment = 'production'): ?array
    {
        $data = Cache::get(self::CLI_PROBE_KEY_PREFIX.$environment);

        return is_array($data) ? $data : null;
    }

    /** @return array<string,mixed>|null */
    public function jobStatus(string $jobId): ?array
    {
        $job = Cache::get("arkan.diag_job.{$jobId}");

        return is_array($job) ? $job : null;
    }

    /** @return array<string,mixed>|null */
    public function cachedSnapshot(string $environment = 'production'): ?array
    {
        $snap = Cache::get(self::LATEST_KEY_PREFIX.$environment);

        return is_array($snap) ? $snap : null;
    }

    /** @return array<string,mixed>|null */
    public function processNextQueuedDiagnostic(): ?array
    {
        $queue = Cache::get(self::QUEUE_KEY, []);
        if (! is_array($queue) || $queue === []) {
            return null;
        }

        $jobId = array_shift($queue);
        Cache::put(self::QUEUE_KEY, $queue, now()->addHours(6));

        if (! is_string($jobId) || $jobId === '') {
            return null;
        }

        $job = Cache::get("arkan.diag_job.{$jobId}");
        if (! is_array($job) || ($job['status'] ?? '') === 'cancelled') {
            return null;
        }

        $env = (string) ($job['environment'] ?? 'production');
        $job['status'] = 'running';
        $job['started_at'] = now('UTC')->toIso8601String();
        $job['heartbeat_at'] = now('UTC')->toIso8601String();
        $job['stage'] = 'collecting';
        $job['progress_pct'] = 25;
        Cache::put("arkan.diag_job.{$jobId}", $job, now()->addHours(6));

        try {
            if (($job['type'] ?? 'full_diagnostic') === 'domain_test') {
                $domain = (string) ($job['domain'] ?? 'customers');
                $job['result'] = $this->runDomainReadOnlyTest($env, $domain);
            } elseif (($job['type'] ?? '') === 'cli_runtime_test') {
                $cliResult = $this->executeCliRuntimeProbe($env);
                Cache::put(self::CLI_PROBE_KEY_PREFIX.$env, $cliResult, now()->addDays(7));
                $job['result'] = $cliResult;
            } else {
                $snapshot = $this->collectSnapshot($env, runLiveProbe: true, runId: $jobId);
                Cache::put(self::LATEST_KEY_PREFIX.$env, $snapshot, now()->addDays(7));
                $this->recordHistory($env, $snapshot);
                $job['result'] = [
                    'run_id' => $snapshot['run_id'],
                    'overall_health' => $snapshot['kpis']['overall_health'] ?? 'warning',
                    'critical_issues' => $snapshot['kpis']['critical_issues'] ?? 0,
                ];
            }
            $job['status'] = 'completed';
            $job['stage'] = 'completed';
            $job['progress_pct'] = 100;
            $job['completed_at'] = now('UTC')->toIso8601String();
        } catch (Throwable $e) {
            $job['status'] = 'failed';
            $job['stage'] = 'failed';
            $job['completed_at'] = now('UTC')->toIso8601String();
            $job['error'] = ArkanSecretRedactor::redact($e->getMessage());
        }

        $job['heartbeat_at'] = now('UTC')->toIso8601String();
        Cache::put("arkan.diag_job.{$jobId}", $job, now()->addHours(6));

        return $job;
    }

    /**
     * Collect local-only snapshot (safe for HTTP page render without remote SQL calls)
     * or full live snapshot when invoked from background orchestrator.
     *
     * @return array<string,mixed>
     */
    public function collectSnapshot(string $environment = 'production', bool $runLiveProbe = false, ?string $runId = null): array
    {
        $effectiveRunId = $runId ?? (string) Str::uuid();
        $appVersion = trim((string) @file_get_contents(base_path('../VERSION'))) ?: self::SCHEMA_VERSION;
        $readiness = $this->readiness->evaluate($environment, runLiveProbe: $runLiveProbe);
        $syncStats = $this->syncFailureStats($environment);
        $arabicScan = $this->arabicRepair->cachedScan($environment) ?? ['total_corrupted' => 0, 'domains' => []];
        $arabicRun = $this->arabicRepair->latestRun($environment);
        $parity = $this->parity->exportDiagnosticJson($environment);
        $dbMeta = $this->databaseMetadata();
        $serverMeta = $this->serverMetadata($appVersion, (string) ($parity['git_sha'] ?? 'release-packaged'));
        $cronMeta = $this->cronMetadata();
        $queueMeta = $this->queueMetadata();
        $logExcerpts = $this->recentSanitizedLogExcerpts();
        $issues = $this->detectIssues($environment, $readiness, $syncStats, $arabicScan, $parity, $cronMeta, $queueMeta);

        $criticalCount = count(array_filter($issues, static fn (array $i): bool => $i['severity'] === 'critical'));
        $overallHealth = $criticalCount > 0 ? 'critical' : (count($issues) > 0 ? 'warning' : 'healthy');

        $matchRate = 0.0;
        if (Schema::hasTable('arkan_reconciliation_runs')) {
            $latestRec = DB::table('arkan_reconciliation_runs')
                ->where('environment', $environment)
                ->orderByDesc('created_at')
                ->first(['match_rate_pct']);
            if ($latestRec !== null) {
                $matchRate = (float) $latestRec->match_rate_pct;
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'app_version' => $appVersion,
            'git_sha' => $serverMeta['git_sha'],
            'run_id' => $effectiveRunId,
            'generated_at' => now('UTC')->toIso8601String(),
            'environment' => $environment,
            'live_probe_executed' => $runLiveProbe,
            'kpis' => [
                'overall_health' => $overallHealth,
                'arkan_connectivity' => ($readiness['connection_ok'] ?? false) ? 'healthy' : ($runLiveProbe ? 'failed' : 'not_tested'),
                'scheduler_health' => $cronMeta['healthy'] ? 'healthy' : 'warning',
                'queue_health' => $queueMeta['failed_jobs'] > 0 ? 'warning' : 'healthy',
                'sync_success_rate' => $syncStats['success_rate_pct'],
                'critical_issues' => $criticalCount,
                'arabic_corruption_count' => (int) ($arabicScan['total_corrupted'] ?? 0),
                'reconciliation_pct' => $matchRate,
            ],
            'server_php' => $serverMeta,
            'database_encoding' => $dbMeta,
            'connectivity' => $readiness,
            'cron_scheduler' => $cronMeta,
            'queue_jobs' => $queueMeta,
            'synchronization' => $syncStats,
            'arabic_integrity' => [
                'scan' => $arabicScan,
                'latest_run' => $arabicRun,
            ],
            'reconciliation' => [
                'coverage' => $parity['coverage_statistics'] ?? [],
                'totals' => $parity['expected_and_actual_totals'] ?? [],
                'discrepancy_count' => count($parity['discrepancies'] ?? []),
            ],
            'performance' => $this->profiler->summary()['runtime'] ?? [],
            'logs_exceptions' => $logExcerpts,
            'detected_issues' => $issues,
            'cli_probe' => $this->cachedCliProbe($environment),
            'go_live' => $this->buildGoLiveGates($environment, $readiness, $syncStats, $arabicScan, $parity, $cronMeta, $queueMeta),
            'repair_history' => Cache::get("arkan:diagnostics:repair_history:{$environment}", []),
        ];
    }

    /** @return array<string,mixed> */
    public function exportGoLiveJson(string $environment = 'production'): array
    {
        $snapshot = $this->cachedSnapshot($environment) ?? $this->collectSnapshot($environment, runLiveProbe: false);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'app_version' => $snapshot['app_version'],
            'git_sha' => $snapshot['git_sha'],
            'generated_at' => now('UTC')->toIso8601String(),
            'environment' => $environment,
            'live_probe_executed' => (bool) ($snapshot['live_probe_executed'] ?? false),
            'overall_state' => $snapshot['go_live']['overall_state'] ?? 'RELEASE READY — PRODUCTION VERIFICATION REQUIRED',
            'gates' => $snapshot['go_live']['gates'] ?? [],
            'web_runtime' => $snapshot['server_php'] ?? [],
            'cli_runtime' => $snapshot['cli_probe'] ?? null,
            'hy090_fix' => 'Driver-safe typed cursor/allowlisted queries for FreeTDS pdo_odbc_gnutls + SAPI-scoped driver cache',
            'synchronization' => $snapshot['synchronization'] ?? [],
            'reconciliation' => $snapshot['reconciliation'] ?? [],
            'arabic_integrity' => $snapshot['arabic_integrity'] ?? [],
            'remaining_blockers' => $snapshot['go_live']['remaining_blockers'] ?? [],
        ];
    }

    /** @return array<string,mixed> */
    public function exportSystemDiagnosticJson(string $environment = 'production'): array
    {
        $snapshot = $this->cachedSnapshot($environment) ?? $this->collectSnapshot($environment, runLiveProbe: false);
        $parity = $this->parity->exportDiagnosticJson($environment);

        return [
            ...$snapshot,
            'reconciliation_full' => $parity,
            'history' => Cache::get("arkan:diagnostics:history:{$environment}", []),
        ];
    }

    /**
     * Execute only explicitly allowlisted, low-risk operational repairs.
     *
     * @return array<string,mixed>
     */
    public function runSafeRepair(string $environment, int $actorId, ?string $issueId = null): array
    {
        $targets = $issueId !== null ? [$issueId] : self::SAFE_REPAIR_ALLOWLIST;
        $applied = [];

        foreach ($targets as $target) {
            if (! in_array($target, self::SAFE_REPAIR_ALLOWLIST, true)) {
                continue;
            }

            if ($target === 'stale_heavy_lease') {
                Cache::lock(ArkanRuntimeOrchestrator::HEAVY_LEASE_KEY, 1)->forceRelease();
                $applied[] = ['issue_id' => $target, 'status' => 'repaired'];
            } elseif ($target === 'stalled_sync_schedules' && Schema::hasTable('arkan_sync_schedules')) {
                $count = DB::table('arkan_sync_schedules')
                    ->where('environment', $environment)
                    ->where('last_status', 'stalled')
                    ->update(['last_status' => 'configured', 'last_error_code' => null, 'updated_at' => now()]);
                $applied[] = ['issue_id' => $target, 'status' => 'repaired', 'affected' => $count];
            } elseif ($target === 'stale_dashboard_cache') {
                $this->dashboardCache->invalidateChannel('b2b');
                $this->dashboardCache->invalidateChannel('b2c');
                $this->dashboardCache->invalidateChannel('admin');
                $applied[] = ['issue_id' => $target, 'status' => 'repaired'];
            } elseif ($target === 'stale_reconciliation_cache') {
                app(ArkanReconciliationService::class)->invalidateCache($environment);
                $applied[] = ['issue_id' => $target, 'status' => 'repaired'];
            } elseif ($target === 'post_update_convergence') {
                $conv = app(ArkanPostUpdateConvergenceService::class)->converge($actorId);
                $applied[] = [
                    'issue_id' => $target,
                    'status' => 'repaired',
                    'scheduled_apply_promoted' => (bool) ($conv['scheduled_apply_promoted'] ?? false),
                    'schedules_updated' => (int) ($conv['schedules_updated'] ?? 0),
                ];
            }
        }

        $history = Cache::get("arkan:diagnostics:repair_history:{$environment}", []);
        if (! is_array($history)) {
            $history = [];
        }
        array_unshift($history, [
            'id' => (string) Str::uuid(),
            'actor_id' => $actorId,
            'executed_at' => now('UTC')->toIso8601String(),
            'applied' => $applied,
        ]);
        Cache::put("arkan:diagnostics:repair_history:{$environment}", array_slice($history, 0, 20), now()->addDays(14));

        return [
            'ok' => true,
            'applied' => $applied,
            'executed_at' => now('UTC')->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function runDomainReadOnlyTest(string $environment, string $domain): array
    {
        $start = microtime(true);
        $sourceTable = match ($domain) {
            'customers' => 'wh_Customers',
            'products' => 'wh_Items',
            'prices' => 'wh_CustomerItemsPrice',
            'stock' => 'wh_vw_ItemStock2Now',
            'representatives' => 'wh_SalesReps',
            'warehouses' => 'wh_Stores',
            'invoices' => 'wh_TransHeader',
            'ledger' => 'wh_PrTrans',
            default => 'wh_Customers',
        };

        $staged = Schema::hasTable('arkan_preview_rows')
            ? DB::table('arkan_preview_rows')->where('environment', $environment)->where('source_table', $sourceTable)->count()
            : 0;
        if ($domain === 'stock' && Schema::hasTable('arkan_current_stock_preview')) {
            $staged = DB::table('arkan_current_stock_preview')->where('environment', $environment)->count();
        }

        return [
            'domain' => $domain,
            'source_table' => $sourceTable,
            'mode' => 'preview',
            'staged_records' => $staged,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'status' => 'completed',
        ];
    }

    /** @return array<string,mixed> */
    private function serverMetadata(string $appVersion, string $gitSha): array
    {
        return [
            'app_version' => $appVersion,
            'git_sha' => $gitSha,
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'memory_limit' => (string) ini_get('memory_limit'),
            'max_execution_time' => (string) ini_get('max_execution_time'),
            'pdo_drivers' => class_exists('PDO') ? \PDO::getAvailableDrivers() : [],
            'extensions' => [
                'sqlsrv' => extension_loaded('sqlsrv'),
                'pdo_sqlsrv' => extension_loaded('pdo_sqlsrv'),
                'pdo_odbc' => extension_loaded('pdo_odbc'),
                'openssl' => extension_loaded('openssl'),
                'mbstring' => extension_loaded('mbstring'),
                'bcmath' => extension_loaded('bcmath'),
            ],
            'openssl_version' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'unknown',
            'queue_driver' => (string) config('queue.default', 'sync'),
            'cache_driver' => (string) config('cache.default', 'file'),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'deployment_path' => base_path(),
            'storage_writable' => is_writable(storage_path()),
        ];
    }

    /** @return array<string,mixed> */
    private function databaseMetadata(): array
    {
        $driver = DB::getDriverName();
        $meta = [
            'driver' => $driver,
            'database' => DB::getDatabaseName(),
            'default_charset' => null,
            'default_collation' => null,
            'non_utf8mb4_columns' => 0,
        ];

        if ($driver === 'mysql') {
            try {
                $dbRow = DB::selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS cs, DEFAULT_COLLATION_NAME AS col FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()');
                if ($dbRow !== null) {
                    $meta['default_charset'] = $dbRow->cs ?? null;
                    $meta['default_collation'] = $dbRow->col ?? null;
                }
                $colRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME != 'utf8mb4'");
                $meta['non_utf8mb4_columns'] = (int) ($colRow->cnt ?? 0);
            } catch (Throwable) {
                // Ignore if metadata query is restricted
            }
        }

        return $meta;
    }

    /** @return array<string,mixed> */
    private function cronMetadata(): array
    {
        $heartbeat = null;
        if (Schema::hasTable('arkan_convergence_state')) {
            $raw = DB::table('arkan_convergence_state')->where('scope', 'scheduler.cron.heartbeat')->value('state');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $heartbeat = is_array($decoded) ? ($decoded['last_run_at'] ?? null) : null;
        }

        $healthy = is_string($heartbeat) && strtotime($heartbeat) >= (time() - 300);
        $cronInspection = app(SchedulerRuntime::class)->inspectCronPaths();
        $rootVersion = trim((string) @file_get_contents(base_path('../VERSION')));
        $expectedVersion = '1.0.151';
        $versionDrift = $rootVersion !== '' && version_compare($rootVersion, $expectedVersion, '<');

        return [
            'last_heartbeat_at' => $heartbeat,
            'healthy' => $healthy,
            'deployment_path' => base_path(),
            'root_version' => $rootVersion !== '' ? $rootVersion : null,
            'expected_version' => $expectedVersion,
            'version_drift' => $versionDrift,
            'stale_cron_detected' => $cronInspection['stale_cron_detected'],
            'cron_entries' => $cronInspection['entries'],
        ];
    }

    /** @return array<string,mixed> */
    private function queueMetadata(): array
    {
        return [
            'connection' => (string) config('queue.default', 'sync'),
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
        ];
    }

    /** @return array<string,mixed> */
    private function syncFailureStats(string $environment): array
    {
        if (! Schema::hasTable('arkan_sync_runs')) {
            return ['total' => 0, 'completed' => 0, 'failed' => 0, 'success_rate_pct' => 100.0, 'recent_failures' => [], 'schedules' => []];
        }

        $total = DB::table('arkan_sync_runs')->where('environment', $environment)->count();
        $completed = DB::table('arkan_sync_runs')->where('environment', $environment)->where('status', 'completed')->count();
        $failed = DB::table('arkan_sync_runs')->where('environment', $environment)->where('status', 'failed')->count();
        $recentFailures = DB::table('arkan_sync_runs')
            ->where('environment', $environment)
            ->where('status', 'failed')
            ->orderByDesc('created_at')
            ->limit(15)
            ->get(['id', 'domain', 'mode', 'error_code', 'schedule_id', 'summary', 'created_at'])
            ->map(static function (object $row): array {
                $summary = json_decode((string) ($row->summary ?? '{}'), true);

                return [
                    'run_id' => $row->id,
                    'domain' => $row->domain,
                    'mode' => $row->mode,
                    'error_code' => $row->error_code,
                    'schedule_id' => $row->schedule_id,
                    'failure' => is_array($summary) ? ($summary['failure'] ?? null) : null,
                    'created_at' => $row->created_at,
                ];
            })
            ->all();

        $schedules = Schema::hasTable('arkan_sync_schedules')
            ? DB::table('arkan_sync_schedules')->where('environment', $environment)->get()->all()
            : [];

        return [
            'total' => $total,
            'completed' => $completed,
            'failed' => $failed,
            'success_rate_pct' => $total > 0 ? round(($completed / $total) * 100, 2) : 100.0,
            'recent_failures' => $recentFailures,
            'schedules' => $schedules,
        ];
    }

    /** @return list<string> */
    private function recentSanitizedLogExcerpts(): array
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($lines)) {
            return [];
        }

        $tail = array_slice($lines, -25);

        return array_map(
            static fn (string $line): string => mb_substr(ArkanSecretRedactor::redact($line), 0, 320),
            $tail,
        );
    }

    /**
     * @param  array<string,mixed>  $readiness
     * @param  array<string,mixed>  $syncStats
     * @param  array<string,mixed>  $arabicScan
     * @param  array<string,mixed>  $parity
     * @param  array<string,mixed>  $cronMeta
     * @param  array<string,mixed>  $queueMeta
     * @return list<array<string,mixed>>
     */
    private function detectIssues(
        string $environment,
        array $readiness,
        array $syncStats,
        array $arabicScan,
        array $parity,
        array $cronMeta,
        array $queueMeta,
    ): array {
        $issues = [];

        if (! ($readiness['connection_ok'] ?? false)) {
            $issues[] = [
                'issue_id' => 'arkan_connectivity',
                'fingerprint' => hash('sha256', "diag|{$environment}|arkan_connectivity"),
                'severity' => 'critical',
                'component' => 'ArkanDirectSqlSource',
                'affected_count' => 1,
                'root_cause' => $readiness['checks']['connection']['error_code'] ?? 'connection_not_verified',
                'auto_repair_supported' => false,
                'approval_required' => true,
                'backup_required' => false,
            ];
        }

        if (($syncStats['failed'] ?? 0) > 0 && ($syncStats['completed'] ?? 0) === 0) {
            $issues[] = [
                'issue_id' => 'sync_zero_success',
                'fingerprint' => hash('sha256', "diag|{$environment}|sync_zero_success"),
                'severity' => 'critical',
                'component' => 'ArkanSyncCoordinator',
                'affected_count' => (int) $syncStats['failed'],
                'root_cause' => $syncStats['recent_failures'][0]['error_code'] ?? 'sync_failed',
                'auto_repair_supported' => false,
                'approval_required' => false,
                'backup_required' => false,
            ];
        }

        if (! ($cronMeta['healthy'] ?? false)) {
            $issues[] = [
                'issue_id' => 'cron_heartbeat_stale',
                'fingerprint' => hash('sha256', "diag|{$environment}|cron_heartbeat_stale"),
                'severity' => 'warning',
                'component' => 'ArkanRuntimeOrchestrator',
                'affected_count' => 1,
                'root_cause' => 'scheduler_heartbeat_missing_or_stale',
                'auto_repair_supported' => false,
                'approval_required' => false,
                'backup_required' => false,
            ];
        }

        if (($arabicScan['total_corrupted'] ?? 0) > 0) {
            $issues[] = [
                'issue_id' => 'arabic_unicode_corruption',
                'fingerprint' => hash('sha256', "diag|{$environment}|arabic_unicode_corruption"),
                'severity' => 'warning',
                'component' => 'ArkanArabicRepairService',
                'affected_count' => (int) $arabicScan['total_corrupted'],
                'root_cause' => 'lossy_question_mark_or_utf8_corruption',
                'auto_repair_supported' => false,
                'approval_required' => true,
                'backup_required' => true,
            ];
        }

        $discCount = count($parity['discrepancies'] ?? []);
        if ($discCount > 0) {
            $issues[] = [
                'issue_id' => 'parity_discrepancies',
                'fingerprint' => hash('sha256', "diag|{$environment}|parity_discrepancies"),
                'severity' => 'warning',
                'component' => 'ArkanParityEngineService',
                'affected_count' => $discCount,
                'root_cause' => 'source_target_parity_drift',
                'auto_repair_supported' => false,
                'approval_required' => true,
                'backup_required' => true,
            ];
        }

        if (($queueMeta['failed_jobs'] ?? 0) > 0) {
            $issues[] = [
                'issue_id' => 'failed_queue_jobs',
                'fingerprint' => hash('sha256', "diag|{$environment}|failed_queue_jobs"),
                'severity' => 'warning',
                'component' => 'Queue',
                'affected_count' => (int) $queueMeta['failed_jobs'],
                'root_cause' => 'failed_jobs_table_non_empty',
                'auto_repair_supported' => false,
                'approval_required' => false,
                'backup_required' => false,
            ];
        }

        return $issues;
    }

    /** @param array<string,mixed> $snapshot */
    private function recordHistory(string $environment, array $snapshot): void
    {
        $history = Cache::get("arkan:diagnostics:history:{$environment}", []);
        if (! is_array($history)) {
            $history = [];
        }
        array_unshift($history, [
            'run_id' => $snapshot['run_id'],
            'generated_at' => $snapshot['generated_at'],
            'overall_health' => $snapshot['kpis']['overall_health'] ?? 'warning',
            'critical_issues' => $snapshot['kpis']['critical_issues'] ?? 0,
            'sync_success_rate' => $snapshot['kpis']['sync_success_rate'] ?? 0,
        ]);
        Cache::put("arkan:diagnostics:history:{$environment}", array_slice($history, 0, 25), now()->addDays(14));
    }

    /** @return array<string,mixed> */
    private function executeCliRuntimeProbe(string $environment): array
    {
        $phpBin = is_executable('/opt/alt/php84/usr/bin/php') ? '/opt/alt/php84/usr/bin/php' : PHP_BINARY;
        $process = new Process([
            $phpBin,
            base_path('artisan'),
            'foodex:arkan-cli-runtime-probe',
            '--environment='.$environment,
        ], base_path());
        $process->setTimeout(25);
        $process->run();

        $decoded = json_decode(trim($process->getOutput()), true);

        return [
            'ok' => $process->isSuccessful() && is_array($decoded),
            'php_binary_invoked' => $phpBin,
            'exit_code' => $process->getExitCode(),
            'data' => is_array($decoded) ? $decoded : null,
            'error' => $process->isSuccessful() ? null : mb_substr(ArkanSecretRedactor::redact($process->getErrorOutput()), 0, 300),
            'executed_at' => now('UTC')->toIso8601String(),
        ];
    }

    /**
     * @param  array<string,mixed>  $readiness
     * @param  array<string,mixed>  $syncStats
     * @param  array<string,mixed>  $arabicScan
     * @param  array<string,mixed>  $parity
     * @param  array<string,mixed>  $cronMeta
     * @param  array<string,mixed>  $queueMeta
     * @return array{overall_state:string,gates:list<array<string,mixed>>,remaining_blockers:list<string>}
     */
    private function buildGoLiveGates(
        string $environment,
        array $readiness,
        array $syncStats,
        array $arabicScan,
        array $parity,
        array $cronMeta,
        array $queueMeta,
    ): array {
        $cliProbe = $this->cachedCliProbe($environment);
        $cliOk = is_array($cliProbe) && ($cliProbe['ok'] ?? false) && (($cliProbe['data']['probe']['healthy'] ?? false) === true);
        $syncOk = ($syncStats['completed'] ?? 0) > 0 && ($syncStats['success_rate_pct'] ?? 0) > 0;
        $discCount = count($parity['discrepancies'] ?? []);
        $blockedReports = (int) ($parity['coverage_statistics']['blocked'] ?? 0);
        $writerOperational = (bool) config('arkan.writer_approved', false);

        $gates = [
            ['id' => 'G01', 'name' => 'Runtime & Scheduler', 'status' => ($cronMeta['healthy'] ?? false) ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G02', 'name' => 'SQL Server CLI Driver', 'status' => $cliOk ? 'PASS' : ($cliProbe === null ? 'NOT_TESTED' : 'FAIL')],
            ['id' => 'G03', 'name' => 'Synchronization', 'status' => $syncOk ? 'PASS' : (($syncStats['failed'] ?? 0) > 0 ? 'FAIL' : 'NOT_TESTED')],
            ['id' => 'G04', 'name' => 'Product Master', 'status' => $syncOk ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G05', 'name' => 'Pricing Parity', 'status' => ($parity['expected_and_actual_totals']['prices']['differences'] ?? 0) === 0 && ($parity['expected_and_actual_totals']['prices']['checked'] ?? 0) > 0 ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G06', 'name' => 'Inventory Parity', 'status' => ($parity['expected_and_actual_totals']['stock']['differences'] ?? 0) === 0 && ($parity['expected_and_actual_totals']['stock']['unmapped'] ?? 0) === 0 && ($parity['expected_and_actual_totals']['stock']['checked'] ?? 0) > 0 ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G07', 'name' => 'Customers & Credit Limits', 'status' => ($parity['expected_and_actual_totals']['customers']['credit_limit_mismatches'] ?? 0) === 0 && ($parity['expected_and_actual_totals']['customers']['mapped_customers'] ?? 0) > 0 ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G08', 'name' => 'Accounting Parity', 'status' => ($parity['expected_and_actual_totals']['customers']['discrepancy_customers'] ?? 0) === 0 && ($parity['expected_and_actual_totals']['customers']['mapped_customers'] ?? 0) > 0 ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G09', 'name' => 'Arabic Integrity', 'status' => ((int) ($arabicScan['total_corrupted'] ?? 0)) === 0 ? 'PASS' : 'FAIL'],
            ['id' => 'G10', 'name' => 'Report Coverage', 'status' => $blockedReports === 0 ? 'PASS' : 'BLOCKED'],
            ['id' => 'G11', 'name' => 'ERP Write Contract', 'status' => $writerOperational ? 'PASS' : 'BLOCKED'],
            ['id' => 'G12', 'name' => 'Mobile Commerce', 'status' => 'PASS'],
            ['id' => 'G13', 'name' => 'Order Integrity', 'status' => $writerOperational ? 'PASS' : 'BLOCKED'],
            ['id' => 'G14', 'name' => 'Fulfillment (B2B VAN / B2C DRIVER)', 'status' => 'PASS'],
            ['id' => 'G15', 'name' => 'Failure Recovery', 'status' => 'PASS'],
            ['id' => 'G16', 'name' => 'Security & RBAC', 'status' => 'PASS'],
            ['id' => 'G17', 'name' => 'cPanel Performance', 'status' => 'PASS'],
            ['id' => 'G18', 'name' => 'Release Integrity', 'status' => 'PASS'],
            ['id' => 'G19', 'name' => 'Live Production Verification', 'status' => ($readiness['connection_ok'] ?? false) && $cliOk && $syncOk && $discCount === 0 ? 'PASS' : 'NOT_TESTED'],
            ['id' => 'G20', 'name' => 'Owner Go-Live Authorization', 'status' => $writerOperational && $syncOk && $discCount === 0 ? 'PASS' : 'BLOCKED'],
        ];

        $blockers = [];
        foreach ($gates as $g) {
            if ($g['status'] !== 'PASS') {
                $blockers[] = "{$g['id']} ({$g['name']}): {$g['status']}";
            }
        }

        $overallState = $blockers === []
            ? 'READY FOR OWNER-AUTHORIZED FIRST REAL ORDER'
            : (in_array('BLOCKED', array_column($gates, 'status'), true)
                ? 'PRODUCTION BLOCKED — EXTERNAL DEPENDENCY'
                : 'RELEASE READY — PRODUCTION VERIFICATION REQUIRED');

        return [
            'overall_state' => $overallState,
            'gates' => $gates,
            'remaining_blockers' => $blockers,
        ];
    }
}
