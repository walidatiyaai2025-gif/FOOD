<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>FOODEX | {{ __('arkan_integration.diag_center_title') }}</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
<style>
.arkan-diag-shell{display:grid;gap:14px}
.arkan-kpi-8{display:grid;grid-template-columns:repeat(8,minmax(0,1fr));gap:10px}
@media(max-width:1300px){.arkan-kpi-8{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(max-width:720px){.arkan-kpi-8{grid-template-columns:repeat(2,minmax(0,1fr))}}
.arkan-kpi{background:#fff;border:1px solid var(--foodex-border);border-radius:10px;padding:12px}
.arkan-kpi small{display:block;color:var(--foodex-muted);font-size:11px;margin-bottom:4px}
.arkan-kpi strong{font-size:16px;color:var(--foodex-ink)}
.arkan-tabs{display:flex;flex-wrap:wrap;gap:6px;border-bottom:1px solid var(--foodex-border);padding-bottom:8px}
.arkan-tab{padding:7px 11px;border-radius:8px;border:1px solid var(--foodex-border);background:#fff;color:var(--foodex-ink);text-decoration:none;font-size:12px;font-weight:600}
.arkan-tab.active{background:var(--foodex-green);color:#fff;border-color:var(--foodex-green)}
.arkan-card{background:#fff;border:1px solid var(--foodex-border);border-radius:10px;padding:16px}
.arkan-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.arkan-btn{padding:8px 13px;border-radius:8px;border:1px solid var(--foodex-border);background:#fff;color:var(--foodex-ink);font-weight:600;cursor:pointer;text-decoration:none;font-size:13px}
.arkan-btn.primary{background:var(--foodex-green);color:#fff;border-color:var(--foodex-green)}
.arkan-table-wrap{overflow-x:auto}
.arkan-table{width:100%;border-collapse:collapse;font-size:12px}
.arkan-table th,.arkan-table td{border-bottom:1px solid var(--foodex-border);padding:8px;text-align:start}
.arkan-pre{background:var(--foodex-background);border:1px solid var(--foodex-border);border-radius:8px;padding:12px;font-size:12px;overflow:auto;max-height:360px}
</style>
</head>
<body>
<div class="foodex-admin-layout">
<aside class="sidebar">@include('admin._sidebar',['navGroups'=>$navGroups,'navContext'=>$navContext,'user'=>$user])</aside>
<main class="foodex-admin-main foodex-admin-page foodex-settings-surface">
@include('admin._global-header')
@include('admin._admin-center-switcher', ['active' => 'settings'])
<div class="foodex-page-toolbar">
<div>
<h1>{{ __('arkan_integration.diag_center_title') }}</h1>
<small>{{ $snapshot['generated_at'] ?? '' }} · {{ $environment }} · v{{ $snapshot['app_version'] ?? '1.0.141' }}</small>
</div>
<div class="arkan-actions">
<a class="arkan-btn" href="{{ route('admin.arkan-integration.index', ['environment' => $environment]) }}">{{ __('arkan_integration.diag_back_to_arkan') }}</a>
<form method="post" action="{{ route('admin.arkan-diagnostics.run') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.diag_run_full') }}</button></form>
<a class="arkan-btn" href="{{ route('admin.arkan-diagnostics.export', ['environment' => $environment]) }}">{{ __('arkan_integration.diag_export_json') }}</a>
</div>
</div>

@if(session('arkan_status'))<div class="arkan-card" style="border-color:var(--foodex-green);margin-bottom:12px">{{ session('arkan_status') }}</div>@endif

<div class="arkan-diag-shell">
<section class="arkan-kpi-8">
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_overall') }}</small><strong>{{ strtoupper((string) ($snapshot['kpis']['overall_health'] ?? 'warning')) }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_connectivity') }}</small><strong>{{ strtoupper((string) ($snapshot['kpis']['arkan_connectivity'] ?? 'not_tested')) }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_scheduler') }}</small><strong>{{ strtoupper((string) ($snapshot['kpis']['scheduler_health'] ?? 'warning')) }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_queue') }}</small><strong>{{ strtoupper((string) ($snapshot['kpis']['queue_health'] ?? 'healthy')) }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_sync_rate') }}</small><strong>{{ $snapshot['kpis']['sync_success_rate'] ?? 0 }}%</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_critical') }}</small><strong>{{ $snapshot['kpis']['critical_issues'] ?? 0 }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_arabic') }}</small><strong>{{ $snapshot['kpis']['arabic_corruption_count'] ?? 0 }}</strong></div>
<div class="arkan-kpi"><small>{{ __('arkan_integration.diag_kpi_reconciliation') }}</small><strong>{{ $snapshot['kpis']['reconciliation_pct'] ?? 0 }}%</strong></div>
</section>

<nav class="arkan-tabs">
@foreach($tabs as $t)
<a class="arkan-tab {{ $activeTab === $t ? 'active' : '' }}" href="{{ route('admin.arkan-diagnostics.index', ['environment' => $environment, 'tab' => $t]) }}">{{ __('arkan_integration.diag_tab_'.$t) }}</a>
@endforeach
</nav>

<section class="arkan-card">
@if($activeTab === 'synchronization')
<div class="arkan-actions" style="margin-bottom:12px">
@foreach($domainTests as $dom)
<form method="post" action="{{ route('admin.arkan-diagnostics.domain-test') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><input type="hidden" name="domain" value="{{ $dom }}"><button class="arkan-btn" type="submit">{{ __('arkan_integration.diag_domain_test', ['domain' => $dom]) }}</button></form>
@endforeach
</div>
<pre class="arkan-pre">{{ json_encode($snapshot['synchronization'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'repair_center')
<div class="arkan-actions" style="margin-bottom:12px">
<form method="post" action="{{ route('admin.arkan-diagnostics.repair') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.diag_repair_all_safe') }}</button></form>
</div>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-diagnostic-issues">
<thead><tr><th>ID</th><th>Severity</th><th>Component</th><th>Count</th><th>Root Cause</th></tr></thead> {{-- localization-gate: allow — technical diagnostic columns --}}
<tbody>@forelse($snapshot['detected_issues'] ?? [] as $issue)
<tr><td>{{ $issue['issue_id'] }}</td><td>{{ $issue['severity'] }}</td><td>{{ $issue['component'] }}</td><td>{{ $issue['affected_count'] }}</td><td>{{ $issue['root_cause'] }}</td></tr>
@empty<tr><td colspan="5">{{ __('arkan_integration.no_records') }}</td></tr>@endforelse</tbody>
</table></div>
@elseif($activeTab === 'go_live')
<div class="arkan-actions" style="margin-bottom:12px">
<form method="post" action="{{ route('admin.arkan-diagnostics.cli-runtime-test') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.diag_test_cli_runtime') }}</button></form>
<a class="arkan-btn" href="{{ route('admin.arkan-diagnostics.go-live-export', ['environment' => $environment]) }}">{{ __('arkan_integration.diag_export_go_live') }}</a>
</div>
<p><strong>{{ $snapshot['go_live']['overall_state'] ?? '' }}</strong></p>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-golive-gates">
<thead><tr><th>Gate</th><th>Name</th><th>Status</th></tr></thead> {{-- localization-gate: allow — technical gate columns --}}
<tbody>@foreach($snapshot['go_live']['gates'] ?? [] as $g)
<tr><td>{{ $g['id'] }}</td><td>{{ $g['name'] }}</td><td><strong>{{ $g['status'] }}</strong></td></tr>
@endforeach</tbody>
</table></div>
@elseif($activeTab === 'overview')
<pre class="arkan-pre">{{ json_encode(['kpis' => $snapshot['kpis'] ?? [], 'detected_issues' => $snapshot['detected_issues'] ?? []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'server_php')
<pre class="arkan-pre">{{ json_encode($snapshot['server_php'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'database_encoding')
<pre class="arkan-pre">{{ json_encode($snapshot['database_encoding'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'connectivity')
<pre class="arkan-pre">{{ json_encode($snapshot['connectivity'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'cron_scheduler')
<pre class="arkan-pre">{{ json_encode($snapshot['cron_scheduler'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'queue_jobs')
<pre class="arkan-pre">{{ json_encode($snapshot['queue_jobs'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'arabic_integrity')
<pre class="arkan-pre">{{ json_encode($snapshot['arabic_integrity'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'prices_inventory')
<pre class="arkan-pre">{{ json_encode($snapshot['reconciliation']['totals'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'accounting_reports')
<pre class="arkan-pre">{{ json_encode($snapshot['reconciliation']['coverage'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@elseif($activeTab === 'logs_exceptions')
<pre class="arkan-pre">{{ implode("\n", $snapshot['logs_exceptions'] ?? []) }}</pre>
@else
<pre class="arkan-pre">{{ json_encode($snapshot['repair_history'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
@endif
</section>
</div>
</main>
</div>
</body>
</html>
