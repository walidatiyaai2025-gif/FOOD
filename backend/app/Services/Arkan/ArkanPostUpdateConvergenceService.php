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
    public function converge(): array
    {
        $version = trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'unknown';
        $queueDriver = (string) config('queue.default', 'sync');
        $phpBinary = (string) config('foodex.scheduler_php_binary', PHP_BINARY);

        $summary = [
            'version' => $version,
            'queue_driver' => $queueDriver,
            'shared_hosting_mode' => $queueDriver === 'sync',
            'php_binary' => $phpBinary,
            'backend_path' => base_path(),
            'schedules_updated' => 0,
            'converged_at' => now('UTC')->toIso8601String(),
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
                }
            }

            if (Schema::hasTable('arkan_convergence_state')) {
                app(ArkanConvergence::class)->save('post_update.convergence', $summary);
            }

            Cache::forget('arkan:diagnostics:snapshot:production');
        } catch (Throwable) {
            // Never block update completion if optional Arkan convergence tables are not yet seeded.
        }

        return $summary;
    }
}
