<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Shared-hosting-safe Dashboard KPI & read-model cache with atomic stampede protection,
 * tenant/store/permission-aware keys, and explicit freshness timestamps.
 */
final class DashboardCacheService
{
    /**
     * @param  array<string, mixed>  $scope
     * @return array{data:mixed,refreshed_at:string,cached:bool}
     */
    public function remember(string $channel, string $section, array $scope, int $ttlSeconds, callable $loader): array
    {
        $version = $this->channelVersion($channel);
        ksort($scope);
        $key = 'foodex.dash.'.$channel.'.v'.$version.'.'.$section.'.'.sha1(json_encode($scope, JSON_THROW_ON_ERROR));

        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('data', $cached)) {
            return [
                'data' => $cached['data'],
                'refreshed_at' => (string) ($cached['refreshed_at'] ?? now('UTC')->toIso8601String()),
                'cached' => true,
            ];
        }

        $lock = Cache::lock('lock:'.$key, 10);
        try {
            if ($lock->get()) {
                $secondRead = Cache::get($key);
                if (is_array($secondRead) && array_key_exists('data', $secondRead)) {
                    return [
                        'data' => $secondRead['data'],
                        'refreshed_at' => (string) ($secondRead['refreshed_at'] ?? now('UTC')->toIso8601String()),
                        'cached' => true,
                    ];
                }

                $data = $loader();
                $refreshedAt = now('UTC')->toIso8601String();
                Cache::put($key, ['data' => $data, 'refreshed_at' => $refreshedAt], max(5, $ttlSeconds));

                return [
                    'data' => $data,
                    'refreshed_at' => $refreshedAt,
                    'cached' => false,
                ];
            }
        } catch (Throwable) {
            // Fall through to direct evaluation
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return [
            'data' => $loader(),
            'refreshed_at' => now('UTC')->toIso8601String(),
            'cached' => false,
        ];
    }

    public function invalidateChannel(string $channel): int
    {
        $verKey = 'foodex.dash.ver.'.$channel;
        $next = $this->channelVersion($channel) + 1;
        Cache::forever($verKey, $next);

        return $next;
    }

    public function channelVersion(string $channel): int
    {
        return (int) Cache::get('foodex.dash.ver.'.$channel, 1);
    }
}
