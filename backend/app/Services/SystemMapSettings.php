<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class SystemMapSettings
{
    public const CONFIG_KEY = 'foodex_maps_config';

    public const SECRET_KEY = 'foodex_maps_secret';

    public const CACHE_KEY = 'foodex.system_maps.config';

    /** @var array<string, array{label_en:string,label_ar:string,template:string,attribution:string,requires_key:bool}> */
    public const PROVIDERS = [
        'carto_light' => [
            'label_en' => 'CARTO Positron (Light)',
            'label_ar' => 'خرائط CARTO الفاتحة',
            'template' => 'https://basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png',
            'attribution' => '© OpenStreetMap contributors © CARTO',
            'requires_key' => false,
        ],
        'osm' => [
            'label_en' => 'OpenStreetMap Standard',
            'label_ar' => 'OpenStreetMap القياسية',
            'template' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attribution' => '© OpenStreetMap contributors',
            'requires_key' => false,
        ],
        'maptiler' => [
            'label_en' => 'MapTiler Streets',
            'label_ar' => 'MapTiler للشوارع',
            'template' => 'https://api.maptiler.com/maps/streets-v2/{z}/{x}/{y}.png?key={apiKey}',
            'attribution' => '© MapTiler © OpenStreetMap contributors',
            'requires_key' => true,
        ],
        'mapbox' => [
            'label_en' => 'Mapbox Streets',
            'label_ar' => 'Mapbox للشوارع',
            'template' => 'https://api.mapbox.com/styles/v1/mapbox/streets-v12/tiles/{z}/{x}/{y}?access_token={apiKey}',
            'attribution' => '© Mapbox © OpenStreetMap contributors',
            'requires_key' => true,
        ],
        'thunderforest' => [
            'label_en' => 'Thunderforest Atlas',
            'label_ar' => 'Thunderforest أطلس',
            'template' => 'https://tile.thunderforest.com/atlas/{z}/{x}/{y}.png?apikey={apiKey}',
            'attribution' => '© Thunderforest © OpenStreetMap contributors',
            'requires_key' => true,
        ],
        'custom' => [
            'label_en' => 'Custom HTTPS Tile Server',
            'label_ar' => 'خادم خرائط HTTPS مخصص',
            'template' => '',
            'attribution' => '© Map Tile Provider',
            'requires_key' => false,
        ],
        'none' => [
            'label_en' => 'Marker-Only Mode (No Base Tiles)',
            'label_ar' => 'وضع العلامات فقط (بدون خريطة أساس)',
            'template' => '',
            'attribution' => '',
            'requires_key' => false,
        ],
    ];

    /** @return array<string, mixed> */
    public function get(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $defaults = [
                'enabled' => true,
                'provider' => (string) config('foodex_maps.provider', ''),
                'fallback_provider' => 'carto_light',
                'tile_url' => (string) config('foodex_maps.tile_url', ''),
                'attribution' => (string) config('foodex_maps.attribution', ''),
                'fallback_tile_url' => (string) config('foodex_maps.fallback_tile_url', 'https://basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png'),
                'fallback_attribution' => (string) config('foodex_maps.fallback_attribution', '© OpenStreetMap contributors © CARTO'),
                'default_lat' => 29.3759,
                'default_lng' => 47.9774,
                'default_zoom' => 11,
                'max_zoom' => (int) config('foodex_maps.max_zoom', 19),
                'language' => 'ar',
                'geocode_url' => (string) config('foodex_maps.geocode_url', ''),
                'health_status' => 'untested',
                'last_validated_at' => null,
                'last_error' => null,
                'api_key_configured' => $this->decryptedApiKey() !== null,
            ];

            if (! Schema::hasTable('settings')) {
                return $defaults;
            }

            $raw = DB::table('settings')
                ->whereNull('store_id')
                ->where('key', self::CONFIG_KEY)
                ->value('value');

            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                return $defaults;
            }

            return array_merge($defaults, $decoded, [
                'api_key_configured' => $this->decryptedApiKey() !== null,
            ]);
        });
    }

    /** @param array<string, mixed> $input */
    public function save(array $input, ?string $apiKey = null, bool $clearApiKey = false): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $current = $this->get();
        $provider = (string) ($input['provider'] ?? $current['provider'] ?? '');
        if ($provider !== '' && ! array_key_exists($provider, self::PROVIDERS)) {
            $provider = 'carto_light';
        }

        $fallbackProvider = (string) ($input['fallback_provider'] ?? $current['fallback_provider'] ?? 'carto_light');
        if (! in_array($fallbackProvider, ['carto_light', 'osm', 'none'], true)) {
            $fallbackProvider = 'carto_light';
        }

        $tileUrl = trim((string) ($input['tile_url'] ?? ''));
        if ($tileUrl === '' && $provider !== '' && $provider !== 'custom' && $provider !== 'none') {
            $tileUrl = self::PROVIDERS[$provider]['template'];
        }

        $attribution = trim((string) ($input['attribution'] ?? ''));
        if ($attribution === '' && $provider !== '' && $provider !== 'none') {
            $attribution = self::PROVIDERS[$provider]['attribution'];
        }

        $fallbackUrl = $fallbackProvider === 'none'
            ? ''
            : self::PROVIDERS[$fallbackProvider]['template'];
        $fallbackAttribution = $fallbackProvider === 'none'
            ? ''
            : self::PROVIDERS[$fallbackProvider]['attribution'];

        $lang = (string) ($input['language'] ?? 'ar');
        $payload = [
            'enabled' => (bool) ($input['enabled'] ?? true),
            'provider' => $provider,
            'fallback_provider' => $fallbackProvider,
            'tile_url' => $tileUrl,
            'attribution' => $attribution,
            'fallback_tile_url' => $fallbackUrl,
            'fallback_attribution' => $fallbackAttribution,
            'default_lat' => (float) ($input['default_lat'] ?? 29.3759),
            'default_lng' => (float) ($input['default_lng'] ?? 47.9774),
            'default_zoom' => max(1, min(19, (int) ($input['default_zoom'] ?? 11))),
            'max_zoom' => max(1, min(22, (int) ($input['max_zoom'] ?? 19))),
            'language' => in_array($lang, ['ar', 'en'], true) ? $lang : 'ar',
            'geocode_url' => trim((string) ($input['geocode_url'] ?? '')),
            'health_status' => $current['health_status'] ?? 'untested',
            'last_validated_at' => $current['last_validated_at'] ?? null,
            'last_error' => $current['last_error'] ?? null,
        ];

        $this->upsertSetting(self::CONFIG_KEY, $payload, false);

        if ($clearApiKey) {
            DB::table('settings')->whereNull('store_id')->where('key', self::SECRET_KEY)->delete();
        } elseif ($apiKey !== null && trim($apiKey) !== '') {
            $this->upsertSetting(self::SECRET_KEY, ['encrypted' => Crypt::encryptString(trim($apiKey))], true);
        }

        Cache::forget(self::CACHE_KEY);
    }

    public function reset(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')
                ->whereNull('store_id')
                ->whereIn('key', [self::CONFIG_KEY, self::SECRET_KEY])
                ->delete();
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Validate HTTPS tile provider safely (SSRF-protected) without exposing secrets.
     *
     * @return array{ok:bool,status:string,http_status:?int,latency_ms:?int,message:string}
     */
    public function testConnection(): array
    {
        $cfg = $this->get();
        if (! ($cfg['enabled'] ?? true) || ($cfg['provider'] ?? '') === 'none') {
            $this->updateHealth('marker_only', null);

            return [
                'ok' => true,
                'status' => 'marker_only',
                'http_status' => null,
                'latency_ms' => null,
                'message' => __('system_maps.status_marker_only'),
            ];
        }

        $url = $this->resolveTileTemplate((string) ($cfg['tile_url'] ?: $cfg['fallback_tile_url']), $this->decryptedApiKey());
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            $this->updateHealth('degraded', 'Invalid or missing HTTPS tile URL.');

            return [
                'ok' => false,
                'status' => 'degraded',
                'http_status' => null,
                'latency_ms' => null,
                'message' => __('system_maps.error_invalid_https'),
            ];
        }

        $probeUrl = str_replace(
            ['{s}', '{z}', '{x}', '{y}', '{r}'],
            ['a', '1', '0', '0', ''],
            $url,
        );

        if (! $this->isSafeExternalHttpsUrl($probeUrl)) {
            $this->updateHealth('degraded', 'Blocked unsafe or private network tile host.');

            return [
                'ok' => false,
                'status' => 'degraded',
                'http_status' => null,
                'latency_ms' => null,
                'message' => __('system_maps.error_ssrf_blocked'),
            ];
        }

        $started = microtime(true);
        try {
            $response = Http::timeout(5)
                ->withHeaders(['User-Agent' => 'FOODEX-MapHealthCheck/1.0'])
                ->get($probeUrl);
            $latency = (int) round((microtime(true) - $started) * 1000);
            $httpStatus = $response->status();

            if ($response->successful()) {
                $this->updateHealth('healthy', null);

                return [
                    'ok' => true,
                    'status' => 'healthy',
                    'http_status' => $httpStatus,
                    'latency_ms' => $latency,
                    'message' => __('system_maps.test_passed', ['ms' => $latency]),
                ];
            }

            $err = in_array($httpStatus, [401, 403], true)
                ? 'API key required or rejected (HTTP '.$httpStatus.').'
                : 'Tile provider returned HTTP '.$httpStatus.'.';
            $this->updateHealth('degraded', $err);

            return [
                'ok' => false,
                'status' => 'degraded',
                'http_status' => $httpStatus,
                'latency_ms' => $latency,
                'message' => $err,
            ];
        } catch (Throwable $e) {
            $latency = (int) round((microtime(true) - $started) * 1000);
            $this->updateHealth('offline', 'Tile provider unreachable.');

            return [
                'ok' => false,
                'status' => 'offline',
                'http_status' => null,
                'latency_ms' => $latency,
                'message' => __('system_maps.test_failed'),
            ];
        }
    }

    /** @return array<string, mixed> */
    public function frontendPayload(): array
    {
        $cfg = $this->get();
        $enabled = (bool) ($cfg['enabled'] ?? true);
        $provider = (string) ($cfg['provider'] ?? '');
        $apiKey = $this->decryptedApiKey();

        $primaryUrl = $enabled && $provider !== 'none'
            ? $this->resolveTileTemplate((string) ($cfg['tile_url'] ?? ''), $apiKey)
            : '';
        $fallbackUrl = $enabled && $provider !== 'none'
            ? (string) ($cfg['fallback_tile_url'] ?? '')
            : '';

        // If primary requires {apiKey} and none is configured, automatically drop to fallback URL.
        if (str_contains($primaryUrl, '{apiKey}')) {
            $primaryUrl = '';
        }

        return [
            'enabled' => $enabled,
            'markerOnly' => ! $enabled || $provider === 'none',
            'provider' => $provider,
            'url' => $primaryUrl,
            'attribution' => (string) ($cfg['attribution'] ?? ''),
            'fallbackUrl' => $fallbackUrl,
            'fallbackAttribution' => (string) ($cfg['fallback_attribution'] ?? ''),
            'maxZoom' => (int) ($cfg['max_zoom'] ?? 19),
            'defaultCenter' => [(float) ($cfg['default_lat'] ?? 29.3759), (float) ($cfg['default_lng'] ?? 47.9774)],
            'defaultZoom' => (int) ($cfg['default_zoom'] ?? 11),
            'language' => (string) ($cfg['language'] ?? 'ar'),
            'geocodeUrl' => (string) ($cfg['geocode_url'] ?? ''),
        ];
    }

    public function decryptedApiKey(): ?string
    {
        if (! Schema::hasTable('settings')) {
            return null;
        }

        $raw = DB::table('settings')
            ->whereNull('store_id')
            ->where('key', self::SECRET_KEY)
            ->value('value');

        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $enc = is_array($decoded) ? ($decoded['encrypted'] ?? null) : null;
        if (! is_string($enc) || $enc === '') {
            return null;
        }

        try {
            return Crypt::decryptString($enc);
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveTileTemplate(string $template, ?string $apiKey): string
    {
        $template = trim($template);
        if ($template === '') {
            return '';
        }

        if (str_contains($template, '{apiKey}')) {
            if ($apiKey === null || $apiKey === '') {
                return '';
            }

            return str_replace('{apiKey}', rawurlencode($apiKey), $template);
        }

        return $template;
    }

    private function isSafeExternalHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }

        $ip = gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }

    private function updateHealth(string $status, ?string $error): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $current = $this->get();
        unset($current['api_key_configured']);
        $current['health_status'] = $status;
        $current['last_validated_at'] = now('UTC')->toIso8601String();
        $current['last_error'] = $error;

        $this->upsertSetting(self::CONFIG_KEY, $current, false);
        Cache::forget(self::CACHE_KEY);
    }

    /** @param array<string, mixed> $value */
    private function upsertSetting(string $key, array $value, bool $isSecret): void
    {
        $existing = DB::table('settings')->whereNull('store_id')->where('key', $key)->first(['id']);
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        if ($existing !== null) {
            DB::table('settings')->where('id', $existing->id)->update([
                'value' => $encoded,
                'is_secret' => $isSecret,
                'updated_at' => now(),
            ]);

            return;
        }

        DB::table('settings')->insert([
            'store_id' => null,
            'key' => $key,
            'value' => $encoded,
            'is_secret' => $isSecret,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
