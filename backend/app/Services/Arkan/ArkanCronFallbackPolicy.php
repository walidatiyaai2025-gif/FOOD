<?php

namespace App\Services\Arkan;

/**
 * Shared-hosting execution policy (#4454 W02). Decides one consistent answer
 * for readiness and dispatch so the scheduler never reports "ready" while the
 * dispatcher refuses (or vice versa). A permanent Redis worker is not required.
 */
final class ArkanCronFallbackPolicy
{
    public const MODE_QUEUE_WORKER = 'queue_worker';

    public const MODE_DATABASE_QUEUE_CRON = 'database_queue_cron';

    public const MODE_BOUNDED_CRON = 'bounded_cron';

    public const MODE_BLOCKED = 'blocked';

    public const HEARTBEAT_STALE_SECONDS = 180;

    /**
     * @param  array{queue_connection?:string|null,cache_store?:string|null,redis_available?:bool,jobs_table?:bool,cache_locks_table?:bool,last_heartbeat_age_seconds?:int|null,emergency_stop?:bool}  $env
     * @return array{mode:string,can_dispatch:bool,ready:bool,reasons:list<string>,heartbeat:string,atomic_lock_store:string|null}
     */
    public static function decide(array $env): array
    {
        $queue = strtolower((string) ($env['queue_connection'] ?? 'sync'));
        $cache = strtolower((string) ($env['cache_store'] ?? 'file'));
        $redis = (bool) ($env['redis_available'] ?? false);
        $jobsTable = (bool) ($env['jobs_table'] ?? false);
        $locksTable = (bool) ($env['cache_locks_table'] ?? false);
        $age = $env['last_heartbeat_age_seconds'] ?? null;
        $reasons = [];

        $lockStore = match (true) {
            in_array($cache, ['redis', 'memcached', 'dynamodb'], true) && ($cache !== 'redis' || $redis) => $cache,
            $cache === 'database' && $locksTable => 'database',
            $cache === 'file' => 'file',
            default => null,
        };

        if ($lockStore === null) {
            $reasons[] = 'no_atomic_lock_store';
        }

        $mode = match (true) {
            $queue === 'redis' && $redis => self::MODE_QUEUE_WORKER,
            $queue === 'database' && $jobsTable => self::MODE_DATABASE_QUEUE_CRON,
            in_array($queue, ['sync', 'redis', 'database'], true) => self::MODE_BOUNDED_CRON,
            default => self::MODE_BLOCKED,
        };

        if ($queue === 'redis' && ! $redis) {
            $reasons[] = 'redis_unavailable_using_bounded_cron';
        }
        if ($queue === 'database' && ! $jobsTable) {
            $reasons[] = 'jobs_table_missing_using_bounded_cron';
        }
        if ($mode === self::MODE_BLOCKED) {
            $reasons[] = 'unsupported_queue_connection';
        }

        $heartbeat = match (true) {
            $age === null => 'never',
            $age <= self::HEARTBEAT_STALE_SECONDS => 'healthy',
            default => 'stale',
        };

        if (($env['emergency_stop'] ?? false) === true) {
            $reasons[] = 'emergency_stop_active';
        }

        $canDispatch = $mode !== self::MODE_BLOCKED
            && $lockStore !== null
            && ! in_array('emergency_stop_active', $reasons, true);

        return [
            'mode' => $mode,
            'can_dispatch' => $canDispatch,
            // Readiness is derived from the same decision used for dispatch.
            'ready' => $canDispatch && $heartbeat !== 'stale',
            'reasons' => $reasons,
            'heartbeat' => $heartbeat,
            'atomic_lock_store' => $lockStore,
        ];
    }
}
