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

    public const ROUTE_REDIS = 'redis';

    public const ROUTE_DATABASE = 'database';

    public const ROUTE_SYNC = 'sync';

    /** Redis retry_after must exceed the 250s job timeout or a job may be delivered twice. */
    public const MIN_REDIS_RETRY_AFTER = 251;

    /** Queue connections with a known, reviewed execution path. */
    public const SUPPORTED_QUEUE_CONNECTIONS = ['sync', 'redis', 'database'];

    /**
     * Single routing rule shared by readiness and dispatch (#4454 W02).
     * Returns null when no safe execution path exists (fail-closed).
     */
    public static function route(string $queueConnection, int $redisRetryAfter, bool $sharedCronAllowed, bool $jobsTable): ?string
    {
        if (! in_array($queueConnection, self::SUPPORTED_QUEUE_CONNECTIONS, true)) {
            return null;
        }

        if ($queueConnection === 'redis' && $redisRetryAfter >= self::MIN_REDIS_RETRY_AFTER) {
            return self::ROUTE_REDIS;
        }

        if (! $sharedCronAllowed) {
            return null;
        }

        return $queueConnection === 'database' && $jobsTable ? self::ROUTE_DATABASE : self::ROUTE_SYNC;
    }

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
            in_array($queue, self::SUPPORTED_QUEUE_CONNECTIONS, true) => self::MODE_BOUNDED_CRON,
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

        $emergencyStop = ($env['emergency_stop'] ?? false) === true;
        if ($emergencyStop) {
            $reasons[] = 'emergency_stop_active';
        }

        $canDispatch = $mode !== self::MODE_BLOCKED
            && $lockStore !== null
            && ! $emergencyStop;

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
