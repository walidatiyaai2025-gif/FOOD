<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('system_performance.title') }} · FOODEX</title>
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
            <h1 style="margin:0">{{ __('system_performance.title') }}</h1>
            <p class="muted" style="margin:4px 0 0">{{ __('system_performance.subtitle') }}</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" action="{{ route('admin.system.performance.toggle') }}">
                @csrf
                <input type="hidden" name="enabled" value="{{ $summary['enabled'] ? '0' : '1' }}">
                <button type="submit" class="foodex-btn primary">
                    {{ __($summary['enabled'] ? 'system_performance.disable_btn' : 'system_performance.enable_btn') }}
                </button>
            </form>
            <form method="post" action="{{ route('admin.system.performance.clear') }}">
                @csrf
                <button type="submit" class="foodex-btn">{{ __('system_performance.clear_btn') }}</button>
            </form>
            <a class="foodex-btn" href="{{ route('admin.system.performance.export', ['format' => 'json']) }}">JSON</a>
            <a class="foodex-btn" href="{{ route('admin.system.performance.export', ['format' => 'csv']) }}">CSV</a>
        </div>
    </div>

    @if(session('perf_status'))
        <div class="foodex-alert foodex-alert-success" style="margin-bottom:12px">{{ session('perf_status') }}</div>
    @endif

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:16px;">
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.status') }}</strong><div>{{ __($summary['enabled'] ? 'system_performance.active' : 'system_performance.paused') }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.samples') }}</strong><div>{{ $summary['sample_count'] }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.queue_driver') }}</strong><div>{{ $summary['runtime']['queue_driver'] }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.queue_depth') }}</strong><div>{{ $summary['runtime']['queue_depth'] ?? __('system_performance.unavailable') }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.failed_jobs') }}</strong><div>{{ $summary['runtime']['failed_jobs'] ?? __('system_performance.unavailable') }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.peak_memory') }}</strong><div>{{ $summary['runtime']['peak_memory_mb'] }} MB</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.cpu_load') }}</strong><div>{{ $summary['runtime']['cpu_load_1m'] ?? __('system_performance.unavailable') }}</div></div>
        <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:12px;padding:12px"><strong>{{ __('system_performance.scheduler_hb') }}</strong><div>{{ $summary['runtime']['scheduler_heartbeat'] ?? __('system_performance.unavailable') }}</div></div>
    </div>

    <div class="foodex-card" style="background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:14px;padding:20px">
        <h2 style="margin-top:0">{{ __('system_performance.slow_routes') }}</h2>
        <table class="foodex-table" data-pagination-exempt="bounded-top-30-route-aggregates" style="width:100%;border-collapse:collapse">
            <thead>
                <tr>
                    <th>{{ __('system_performance.route') }}</th>
                    <th>{{ __('system_performance.hits') }}</th>
                    <th>{{ __('system_performance.avg_ms') }}</th>
                    <th>{{ __('system_performance.p95_ms') }}</th>
                    <th>{{ __('system_performance.avg_queries') }}</th>
                    <th>{{ __('system_performance.duplicates') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($summary['routes'] as $r)
                    <tr>
                        <td><code>{{ $r['route'] }}</code></td>
                        <td>{{ $r['hits'] }}</td>
                        <td>{{ $r['avg_ms'] }} ms</td>
                        <td>{{ $r['p95_ms'] }} ms</td>
                        <td>{{ $r['avg_queries'] }}</td>
                        <td>{{ $r['duplicate_queries'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="muted">{{ __('system_performance.no_samples') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
</main>
</div>
</body>
</html>
