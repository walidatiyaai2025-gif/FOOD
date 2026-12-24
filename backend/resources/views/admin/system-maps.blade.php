<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('system_maps.title') }} · FOODEX</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
</head>
<body style="margin:0;background:var(--foodex-background);color:var(--foodex-ink);font-family:var(--foodex-font-ui)">
<div class="foodex-admin-layout">
<aside class="sidebar">@include('admin._sidebar',['navGroups'=>$navGroups,'navContext'=>$navContext,'user'=>$user])</aside>
<main class="foodex-admin-main foodex-admin-page foodex-settings-surface">
@include('admin._global-header')
@include('admin._admin-center-switcher',['active'=>'settings'])
<div class="foodex-page-shell" style="padding:20px;max-width:1280px;margin:0 auto">
    <div class="foodex-page-toolbar" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px">
        <div>
            <h1 style="margin:0">{{ __('system_maps.title') }}</h1>
            <p class="muted" style="margin:4px 0 0">{{ __('system_maps.subtitle') }}</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" action="{{ route('admin.system.maps.test') }}">
                @csrf
                <button type="submit" class="foodex-btn foodex-btn-primary">{{ __('system_maps.test_btn') }}</button>
            </form>
            <form method="post" action="{{ route('admin.system.maps.reset') }}">
                @csrf
                <button type="submit" class="foodex-btn">{{ __('system_maps.reset_btn') }}</button>
            </form>
        </div>
    </div>

    @if(session('maps_status'))
        <div class="foodex-alert foodex-alert-success" style="margin-bottom:12px">{{ session('maps_status') }}</div>
    @endif
    @if(session('maps_error'))
        <div class="foodex-alert foodex-alert-danger" style="margin-bottom:12px">{{ session('maps_error') }}</div>
    @endif

    <div class="foodex-tabs" style="display:flex;gap:8px;margin-bottom:16px">
        <a class="foodex-tab {{ $activeTab === 'config' ? 'is-active' : '' }}" href="{{ route('admin.system.maps.index', ['tab' => 'config']) }}">{{ __('system_maps.tab_config') }}</a>
        <a class="foodex-tab {{ $activeTab === 'preview' ? 'is-active' : '' }}" href="{{ route('admin.system.maps.index', ['tab' => 'preview']) }}">{{ __('system_maps.tab_preview') }}</a>
    </div>

    @if($activeTab === 'config')
    <form method="post" action="{{ route('admin.system.maps.update') }}" class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:14px;padding:20px">
        @csrf
        @method('PUT')
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px">
            <label class="foodex-field">
                <span>{{ __('system_maps.enabled') }}</span>
                <input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])>
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.provider') }}</span>
                <select name="provider">
                    <option value="">{{ __('system_maps.provider_env_default') }}</option>
                    @foreach($providers as $key => $meta)
                        <option value="{{ $key }}" @selected($settings['provider'] === $key)>
                            {{ app()->getLocale() === 'ar' ? $meta['label_ar'] : $meta['label_en'] }}
                        </option>
                    @endforeach
                </select>
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.fallback_provider') }}</span>
                <select name="fallback_provider">
                    <option value="carto_light" @selected($settings['fallback_provider'] === 'carto_light')>CARTO Positron (Light)</option>
                    <option value="osm" @selected($settings['fallback_provider'] === 'osm')>OpenStreetMap</option>
                    <option value="none" @selected($settings['fallback_provider'] === 'none')>{{ __('system_maps.marker_only') }}</option>
                </select>
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.api_key') }}</span>
                <input type="password" name="api_key" value="" autocomplete="new-password" placeholder="{{ $settings['api_key_configured'] ? '•••••••• ('.__('system_maps.configured').')' : __('system_maps.api_key_placeholder') }}">
                @if($settings['api_key_configured'])
                    <small><label><input type="checkbox" name="clear_api_key" value="1"> {{ __('system_maps.clear_api_key') }}</label></small>
                @endif
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.tile_url') }}</span>
                <input type="url" name="tile_url" value="{{ $settings['tile_url'] }}" placeholder="https://...">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.attribution') }}</span>
                <input type="text" name="attribution" value="{{ $settings['attribution'] }}">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.default_lat') }}</span>
                <input type="number" step="0.0001" name="default_lat" value="{{ $settings['default_lat'] }}">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.default_lng') }}</span>
                <input type="number" step="0.0001" name="default_lng" value="{{ $settings['default_lng'] }}">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.default_zoom') }}</span>
                <input type="number" name="default_zoom" min="1" max="19" value="{{ $settings['default_zoom'] }}">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.max_zoom') }}</span>
                <input type="number" name="max_zoom" min="1" max="22" value="{{ $settings['max_zoom'] }}">
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.language') }}</span>
                <select name="language">
                    <option value="ar" @selected($settings['language'] === 'ar')>العربية</option>
                    <option value="en" @selected($settings['language'] === 'en')>English</option>
                </select>
            </label>
            <label class="foodex-field">
                <span>{{ __('system_maps.geocode_url') }}</span>
                <input type="url" name="geocode_url" value="{{ $settings['geocode_url'] }}" placeholder="https://nominatim.openstreetmap.org">
            </label>
        </div>
        <div style="margin-top:16px">
            <button type="submit" class="foodex-btn foodex-btn-primary">{{ __('system_maps.save_btn') }}</button>
        </div>
    </form>
    @else
    @include('admin._map-tile-configuration')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="anonymous">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin="anonymous"></script>
    <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:14px;padding:20px">
        <p><strong>{{ __('system_maps.health_status') }}:</strong> {{ $settings['health_status'] }}
            @if($settings['last_validated_at']) · {{ $settings['last_validated_at'] }} @endif
        </p>
        @if($settings['last_error'])
            <p class="muted">{{ $settings['last_error'] }}</p>
        @endif
        <div id="foodex-central-map-preview" style="height:360px;border-radius:10px;border:1px solid #d5e0d8;margin-top:12px;"></div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        if (!window.L || !window.foodexAddMapTiles) return;
        const cfg = window.FoodexMapTiles || {};
        const center = Array.isArray(cfg.defaultCenter) ? cfg.defaultCenter : [29.3759, 47.9774];
        const map = L.map('foodex-central-map-preview').setView(center, cfg.defaultZoom || 11);
        window.foodexAddMapTiles(map, {});
        L.marker(center).addTo(map);
    });
    </script>
    @endif
</div>
</main>
</div>
</body>
</html>
