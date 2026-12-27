<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Unified resource-aware orchestrator for Arkan background execution on shared hosting.
 *
 * Ensures at most one resource-intensive Arkan task runs at a time under an atomic lease,
 * recovers stale/aborted runs, enforces circuit-breaker backoff on unreachable SQL Server
 * endpoints, and fairly schedules queued manual runs, due schedules, and background probes.
 */
final class ArkanRuntimeOrchestrator
{
    public const HEAVY_LEASE_KEY = 'arkan:orchestrator:heavy_lease';

    public const CIRCUIT_PREFIX = 'arkan:source:circuit_breaker:';

    public const PROBE_QUEUE_KEY = 'arkan:orchestrator:queued_probes';

    public function __construct(
        private readonly ArkanSyncScheduleService $schedules,
        private readonly ArkanGateService $gate,
        private readonly ArkanReadinessService $readiness,
        private readonly ArkanIntegrationSettings $settings,
    ) {}

    /**
     * Execute one bounded Cron tick under a single-task atomic lease.
     *
     * @return array<string,mixed>
     */
    public function tick(): array
    {
        if (Schema::hasTable('arkan_convergence_state')) {
            app(ArkanConvergence::class)->save('scheduler.cron.heartbeat', [
                'last_run_at' => now('UTC')->toIso8601String(),
            ]);
            app(ArkanPostUpdateConvergenceService::class)->ensureConvergedForCurrentVersion();
        }

        if ($this->gate->isPaused()) {
            return ['status' => 'paused', 'dispatched' => 0];
        }

        $lock = Cache::lock(self::HEAVY_LEASE_KEY, 600);
        if (! $lock->get()) {
            return ['status' => 'lease_held', 'dispatched' => 0];
        }

        try {
            $recovered = $this->recoverStaleRuns();
            $envForRecovery = (string) ($this->settings->snapshot()['environment'] ?? 'production');
            app(ArkanParityEngineService::class)->recoverStaleResyncJob($envForRecovery);
            $probeResult = $this->processNextQueuedProbe();
            $reconcileResult = app(ArkanReconciliationService::class)->processNextQueued();
            $resyncResult = app(ArkanParityEngineService::class)->processNextQueuedResync();
            $diagResult = app(ArkanSystemDiagnosticService::class)->processNextQueuedDiagnostic();
            $dispatched = $this->schedules->dispatchDue(true);

            $snapshot = $this->settings->snapshot();
            $env = (string) ($snapshot['environment'] ?? 'production');
            if ($this->gate->allowsRealSourceTrials()
                && $this->gate->allowsScheduledApply()
                && ($snapshot['enabled'] ?? false)
                && ! $this->circuitState($env)['open']) {
                if (Schema::hasTable('arkan_operational_jobs')
                    && DB::table('arkan_operational_jobs')->where('status', 'pending')->exists()) {
                    try {
                        app(ArkanOperationalSync::class)->run(50);
                    } catch (Throwable) {
                        // Bounded operational materialization; never block Cron tick.
                    }
                }

                if ($env === 'production' && Cache::add('arkan:orchestrator:stock_sync_cooldown', true, 120)) {
                    try {
                        app(ArkanCurrentStockSync::class)->run();
                        app(ArkanParityEngineService::class)->applyAuthoritativeArkanSnapshots($env, 'stock');
                    } catch (Throwable) {
                        // Keep stock sync non-fatal; circuit breaker / next tick will retry.
                    }
                }
            }
        } finally {
            $lock->release();
        }

        // Repair scan and batch execution acquire their own lease inside ArkanArabicRepairService.
        $arabicRepair = app(ArkanArabicRepairService::class);
        $scanResult = $arabicRepair->processNextQueuedScan();
        $repairBatch = $arabicRepair->processActiveRunBatch(50);

        return [
            'status' => 'ok',
            'recovered' => $recovered,
            'probe' => $probeResult,
            'reconcile' => $reconcileResult,
            'corrective_resync' => $resyncResult,
            'diagnostics' => $diagResult,
            'arabic_scan' => $scanResult,
            'arabic_repair' => $repairBatch,
            'dispatched' => $dispatched,
        ];
    }

    /**
     * Queue a bounded background connection/readiness probe without blocking HTTP requests.
     */
    public function enqueueProbe(string $environment, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $payload = [
            'id' => $jobId,
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'queued_at' => now('UTC')->toIso8601String(),
            'completed_at' => null,
            'result' => null,
            'error' => null,
        ];

        Cache::put("arkan.probe_job.{$jobId}", $payload, now()->addHours(2));

        $queue = Cache::get(self::PROBE_QUEUE_KEY, []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put(self::PROBE_QUEUE_KEY, array_slice($queue, -20), now()->addHours(2));

        return $jobId;
    }

    /** @return array<string,mixed>|null */
    public function probeStatus(string $jobId): ?array
    {
        $data = Cache::get("arkan.probe_job.{$jobId}");

        return is_array($data) ? $data : null;
    }

    /**
     * Recover stale `running` runs whose PHP process exited unexpectedly.
     */
    public function recoverStaleRuns(int $staleMinutes = 5): int
    {
        if (! Schema::hasTable('arkan_sync_runs')) {
            return 0;
        }

        $cutoff = now('UTC')->subMinutes($staleMinutes);

        return DB::table('arkan_sync_runs')
            ->where('status', 'running')
            ->where('updated_at', '<', $cutoff)
            ->update([
                'status' => 'queued',
                'error_code' => 'stale_lease_recovered',
                'updated_at' => now('UTC'),
            ]);
    }

    /**
     * Circuit breaker check for remote SQL Server availability.
     *
     * @return array{open:bool,failures:int,retry_after_seconds:int}
     */
    public function circuitState(string $environment): array
    {
        $raw = Cache::get(self::CIRCUIT_PREFIX.$environment);
        if (! is_array($raw)) {
            return ['open' => false, 'failures' => 0, 'retry_after_seconds' => 0];
        }

        $openUntil = isset($raw['open_until']) ? (int) $raw['open_until'] : 0;
        $now = time();
        $retryAfter = max(0, $openUntil - $now);

        return [
            'open' => $retryAfter > 0,
            'failures' => (int) ($raw['failures'] ?? 0),
            'retry_after_seconds' => $retryAfter,
        ];
    }

    public function recordSourceSuccess(string $environment): void
    {
        Cache::forget(self::CIRCUIT_PREFIX.$environment);
    }

    public function recordSourceFailure(string $environment, bool $isAuthFailure = false): void
    {
        if ($isAuthFailure) {
            // Do not open network circuit breaker for SQL 18456 auth rejection,
            // so valid credential updates can be tested immediately.
            return;
        }

        $raw = Cache::get(self::CIRCUIT_PREFIX.$environment, ['failures' => 0]);
        $failures = (int) ($raw['failures'] ?? 0) + 1;

        $backoffSeconds = match (true) {
            $failures >= 6 => 900,
            $failures >= 4 => 300,
            $failures >= 3 => 120,
            default => 0,
        };

        Cache::put(self::CIRCUIT_PREFIX.$environment, [
            'failures' => $failures,
            'open_until' => $backoffSeconds > 0 ? time() + $backoffSeconds : 0,
            'updated_at' => now('UTC')->toIso8601String(),
        ], now()->addMinutes(30));
    }

    /** @return array<string,mixed>|null */
    private function processNextQueuedProbe(): ?array
    {
        $queue = Cache::get(self::PROBE_QUEUE_KEY, []);
        if (! is_array($queue) || $queue === []) {
            return null;
        }

        $jobId = array_shift($queue);
        Cache::put(self::PROBE_QUEUE_KEY, $queue, now()->addHours(2));

        if (! is_string($jobId) || $jobId === '') {
            return null;
        }

        $job = Cache::get("arkan.probe_job.{$jobId}");
        if (! is_array($job)) {
            return null;
        }

        $env = (string) ($job['environment'] ?? $this->settings->snapshot()['environment']);
        $job['status'] = 'running';
        $job['started_at'] = now('UTC')->toIso8601String();
        Cache::put("arkan.probe_job.{$jobId}", $job, now()->addHours(2));

        try {
            $result = $this->readiness->evaluate($env, runLiveProbe: true);
            $job['status'] = ($result['connection_ok'] ?? false) ? 'completed' : 'failed';
            $job['completed_at'] = now('UTC')->toIso8601String();
            $job['result'] = [
                'connection_ok' => (bool) ($result['connection_ok'] ?? false),
                'score' => (int) ($result['score'] ?? 0),
                'total_checks' => (int) ($result['total_checks'] ?? 0),
                'error_code' => $result['checks']['connection']['error_code'] ?? null,
            ];
            if (($result['connection_ok'] ?? false) === true) {
                $this->recordSourceSuccess($env);
            } else {
                $this->recordSourceFailure($env);
            }
        } catch (Throwable $e) {
            $this->recordSourceFailure($env);
            $job['status'] = 'failed';
            $job['completed_at'] = now('UTC')->toIso8601String();
            $job['error'] = mb_substr($e->getMessage(), 0, 220);
        }

        Cache::put("arkan.probe_job.{$jobId}", $job, now()->addHours(2));

        return $job;
    }
}
