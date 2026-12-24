<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Low-overhead Production Performance Profiler with sanitized SQL fingerprints
 * and bounded ring-buffer storage (no secrets, no SQL bindings, no request bodies).
 */
final class PerformanceProfilerService
{
    public const ENABLED_KEY = 'foodex.perf_profiler.enabled';

    public const SAMPLES_KEY = 'foodex.perf_profiler.samples';

    public const MAX_SAMPLES = 120;

    public function isEnabled(): bool
    {
        try {
            return (bool) Cache::get(self::ENABLED_KEY, true);
        } catch (Throwable) {
            return false;
        }
    }

    public function setEnabled(bool $enabled): void
    {
        try {
            Cache::forever(self::ENABLED_KEY, $enabled);
        } catch (Throwable) {
            // Non-fatal
        }
    }

    public function clear(): void
    {
        try {
            Cache::forget(self::SAMPLES_KEY);
        } catch (Throwable) {
            // Non-fatal
        }
    }

    public function fingerprintSql(string $sql): string
    {
        $normalized = preg_replace("/'([^'\\\\]|\\\\.)*'/", '?', $sql) ?? $sql;
        $normalized = preg_replace('/\b\d+(\.\d+)?\b/', '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', trim($normalized)) ?? $normalized;

        return mb_substr($normalized, 0, 220);
    }

    /**
     * @param  list<array{fingerprint:string,time_ms:float}>  $queries
     */
    public function recordSample(string $routeName, string $method, float $durationMs, array $queries): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            $queryCount = count($queries);
            $sqlTimeMs = 0.0;
            $fingerprintCounts = [];
            $slowQueries = [];

            foreach ($queries as $q) {
                $t = $q['time_ms'];
                $fp = $q['fingerprint'];
                $sqlTimeMs += $t;
                if ($fp !== '') {
                    $fingerprintCounts[$fp] = ($fingerprintCounts[$fp] ?? 0) + 1;
                    if ($t >= 50.0) {
                        $slowQueries[] = ['fingerprint' => $fp, 'time_ms' => round($t, 2)];
                    }
                }
            }

            $duplicates = 0;
            foreach ($fingerprintCounts as $count) {
                if ($count > 1) {
                    $duplicates += ($count - 1);
                }
            }

            $sample = [
                'route' => mb_substr($routeName, 0, 120),
                'method' => $method,
                'duration_ms' => round($durationMs, 2),
                'query_count' => $queryCount,
                'sql_ms' => round($sqlTimeMs, 2),
                'duplicate_queries' => $duplicates,
                'potential_n_plus_one' => $duplicates >= 5,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'slow_queries' => array_slice($slowQueries, 0, 5),
                'recorded_at' => now('UTC')->toIso8601String(),
            ];

            $samples = Cache::get(self::SAMPLES_KEY, []);
            if (! is_array($samples)) {
                $samples = [];
            }
            $samples[] = $sample;
            if (count($samples) > self::MAX_SAMPLES) {
                $samples = array_slice($samples, -self::MAX_SAMPLES);
            }
            Cache::put(self::SAMPLES_KEY, $samples, now()->addHours(24));
        } catch (Throwable) {
            // Profiler failures must never break requests.
        }
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $samples = [];
        try {
            $raw = Cache::get(self::SAMPLES_KEY, []);
            if (is_array($raw)) {
                $samples = $raw;
            }
        } catch (Throwable) {
            $samples = [];
        }

        $byRoute = [];
        $slowList = [];
        foreach ($samples as $s) {
            if (! is_array($s)) {
                continue;
            }
            $key = (string) ($s['method'] ?? 'GET').' '.(string) ($s['route'] ?? 'unknown');
            $byRoute[$key]['route'] = $key;
            $byRoute[$key]['durations'][] = (float) ($s['duration_ms'] ?? 0);
            $byRoute[$key]['queries'][] = (int) ($s['query_count'] ?? 0);
            $byRoute[$key]['sql_ms'][] = (float) ($s['sql_ms'] ?? 0);
            $byRoute[$key]['duplicates'] = ($byRoute[$key]['duplicates'] ?? 0) + (int) ($s['duplicate_queries'] ?? 0);
            $byRoute[$key]['last_at'] = (string) ($s['recorded_at'] ?? '');

            if (! empty($s['slow_queries']) && is_array($s['slow_queries'])) {
                foreach ($s['slow_queries'] as $sq) {
                    $slowList[] = $sq + ['route' => $key, 'recorded_at' => $s['recorded_at'] ?? null];
                }
            }
        }

        $routes = [];
        foreach ($byRoute as $entry) {
            $d = $entry['durations'];
            sort($d);
            $n = count($d);
            $p95Idx = max(0, (int) ceil(0.95 * $n) - 1);
            $routes[] = [
                'route' => $entry['route'],
                'hits' => $n,
                'avg_ms' => round(array_sum($d) / max(1, $n), 2),
                'p95_ms' => round((float) ($d[$p95Idx] ?? 0), 2),
                'max_ms' => round((float) max($d), 2),
                'avg_queries' => round(array_sum($entry['queries']) / max(1, $n), 1),
                'avg_sql_ms' => round(array_sum($entry['sql_ms']) / max(1, $n), 2),
                'duplicate_queries' => (int) $entry['duplicates'],
                'last_at' => $entry['last_at'],
            ];
        }

        usort($routes, static fn (array $a, array $b): int => $b['p95_ms'] <=> $a['p95_ms']);

        $schedulerHeartbeat = null;
        $queueDepth = null;
        $failedJobs = null;
        try {
            if (Schema::hasTable('arkan_convergence_state')) {
                $hb = DB::table('arkan_convergence_state')->where('scope', 'scheduler.cron.heartbeat')->value('state');
                $decoded = is_string($hb) ? json_decode($hb, true) : null;
                $schedulerHeartbeat = is_array($decoded) ? ($decoded['last_run_at'] ?? null) : null;
            }
            if (Schema::hasTable('jobs')) {
                $queueDepth = DB::table('jobs')->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return [
            'enabled' => $this->isEnabled(),
            'sample_count' => count($samples),
            'routes' => array_slice($routes, 0, 30),
            'slow_queries' => array_slice(array_reverse($slowList), 0, 25),
            'runtime' => [
                'php_version' => PHP_VERSION,
                'queue_driver' => (string) config('queue.default', 'sync'),
                'cache_driver' => (string) config('cache.default', 'file'),
                'queue_depth' => $queueDepth,
                'failed_jobs' => $failedJobs,
                'scheduler_heartbeat' => $schedulerHeartbeat,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'cpu_load_1m' => function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? null) : null,
            ],
            'generated_at' => now('UTC')->toIso8601String(),
        ];
    }
}
