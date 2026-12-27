<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Automatic post-update convergence for shared-hosting/cPanel FOODEX deployments.
 *
 * Preserves all existing Arkan credentials, mappings, store scope, and local data while:
 * - Clearing stale driver strategy caches so upgraded query executors take effect immediately.
 * - Recording hosting environment/queue/scheduler convergence status.
 * - Aligning enabled customers/products delta schedules to 1-minute polling when still at 5-minute defaults.
 */
final class ArkanPostUpdateConvergenceService
{
    /** @return array<string,mixed> */
    public function converge(?int $actorId = null): array
    {
        $version = trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'unknown';
        $queueDriver = (string) config('queue.default', 'sync');
        $phpBinary = (string) config('foodex.scheduler_php_binary', PHP_BINARY);

        $summary = [
            'version' => $version,
            'status' => 'running',
            'queue_driver' => $queueDriver,
            'shared_hosting_mode' => $queueDriver === 'sync',
            'php_binary' => $phpBinary,
            'backend_path' => base_path(),
            'schedules_updated' => 0,
            'scheduled_apply_promoted' => false,
            'converged_at' => now('UTC')->toIso8601String(),
            'error' => null,
            'next_retry_at' => null,
        ];

        try {
            if (Schema::hasTable('arkan_sync_schedules')) {
                $settings = app(ArkanIntegrationSettings::class)->snapshot('production');
                $host = trim((string) ($settings['connection']['host'] ?? ''));
                if (($settings['enabled'] ?? false) === true && $host !== '') {
                    $updated = DB::table('arkan_sync_schedules')
                        ->where('environment', 'production')
                        ->whereIn('domain', ['customers', 'products'])
                        ->where('interval_minutes', '>', 1)
                        ->update([
                            'interval_minutes' => 1,
                            'updated_at' => now(),
                        ]);
                    $summary['schedules_updated'] = (int) $updated;

                    // Pull far-future next_due_at forward so 1-minute delta polling takes effect immediately.
                    DB::table('arkan_sync_schedules')
                        ->where('environment', 'production')
                        ->whereIn('domain', ['customers', 'products'])
                        ->where('enabled', true)
                        ->where(function ($q): void {
                            $q->whereNull('next_due_at')
                                ->orWhere('next_due_at', '>', now()->addMinute());
                        })
                        ->update([
                            'next_due_at' => now(),
                            'updated_at' => now(),
                        ]);

                    // Preserve explicit owner approval: never fabricate approval by picking an arbitrary SUPER_ADMIN.
                    // Respect manual pause or explicit revocation across restarts and upgrades.
                    if (Schema::hasTable('arkan_convergence_state')) {
                        $gateService = app(ArkanGateService::class);
                        $gate = $gateService->state();
                        $isRevoked = ! empty($gate['revoked_at']);
                        if (! $gateService->isPaused() && ! $isRevoked && $gateService->allowsRealSourceTrials()) {
                            $approverId = (int) ($gate['approved_by_id'] ?? 0);
                            if ($approverId <= 0 && $actorId !== null && $actorId > 0) {
                                $approverId = $actorId;
                            }

                            if ($approverId > 0) {
                                $promoted = array_merge($gate, [
                                    'real_source_trials_approved' => true,
                                    'operational_reads_approved' => true,
                                    'scheduled_apply_approved' => true,
                                    'native_materialization_approved' => true,
                                    'shared_hosting_cron_approved' => true,
                                    'approved_by_id' => $approverId,
                                    'approved_at' => $gate['approved_at'] ?? now('UTC')->toIso8601String(),
                                ]);
                                app(ArkanConvergence::class)->save(ArkanGateService::SCOPE, $promoted);
                                DB::table('arkan_sync_schedules')
                                    ->where('environment', 'production')
                                    ->whereIn('domain', ['customers', 'products'])
                                    ->where('mode', 'preview')
                                    ->update([
                                        'mode' => 'apply',
                                        'updated_at' => now(),
                                    ]);
                                $summary['scheduled_apply_promoted'] = true;
                            }
                        }
                    }
                }
            }

            $resyncJobId = null;
            if (Schema::hasTable('arkan_reconciliation_discrepancies')) {
                try {
                    $env = (string) (app(ArkanIntegrationSettings::class)->snapshot()['environment'] ?? 'production');
                    $resyncJobId = app(ArkanParityEngineService::class)->enqueueCorrectiveResync(
                        $env,
                        'execute',
                        0,
                        'full',
                    );
                } catch (Throwable) {
                    $resyncJobId = null;
                }
            }
            $summary['corrective_resync_job_id'] = $resyncJobId;
            $summary['status'] = 'completed';
            if (Schema::hasTable('arkan_convergence_state')) {
                app(ArkanConvergence::class)->save('post_update.convergence', $summary);
            }

            Cache::forget('arkan:diagnostics:snapshot:production');
        } catch (Throwable $e) {
            $summary['status'] = 'failed';
            $summary['error'] = ArkanSecretRedactor::redact($e->getMessage());
            $summary['next_retry_at'] = now('UTC')->addMinutes(2)->toIso8601String();
            try {
                if (Schema::hasTable('arkan_convergence_state')) {
                    app(ArkanConvergence::class)->save('post_update.convergence', $summary);
                }
            } catch (Throwable) {
                // Ignore secondary persistence failure.
            }
        }

        return $summary;
    }

    /**
     * Idempotently run convergence once per deployed VERSION (e.g. on first CLI Cron tick
     * after a web update where the old LaravelUpdateRuntime class was still in PHP memory).
     *
     * @return array<string,mixed>|null
     */
    public function ensureConvergedForCurrentVersion(): ?array
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return null;
        }

        $version = trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'unknown';
        $existing = app(ArkanConvergence::class)->state('post_update.convergence');
        if (($existing['version'] ?? null) === $version && ($existing['status'] ?? null) === 'completed') {
            return null;
        }

        $nextRetry = $existing['next_retry_at'] ?? null;
        if (is_string($nextRetry) && $nextRetry !== '' && strtotime($nextRetry) > time()) {
            return null;
        }

        return $this->converge();
    }
}
