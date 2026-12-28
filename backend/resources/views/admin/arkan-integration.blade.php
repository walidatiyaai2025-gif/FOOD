<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('arkan_integration.title') }} · FOODEX</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
<style>
body{margin:0;background:var(--foodex-background);color:var(--foodex-ink);font-family:var(--foodex-font-ui)}
.arkan-workspace{width:100%;max-width:none;display:grid;gap:16px;margin:0}
.arkan-card{background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:16px;padding:20px;box-shadow:var(--foodex-shadow-sm);min-width:0}
.arkan-card h2{margin:0 0 8px;font-size:1.1rem}
.arkan-card h3{margin:0 0 6px;font-size:.98rem}
.arkan-header-row{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap}
.arkan-tabs{display:flex;gap:6px;overflow-x:auto;scrollbar-width:thin;padding:4px 0;border-bottom:1px solid var(--foodex-border)}
.arkan-tab{display:inline-flex;align-items:center;justify-content:center;min-height:42px;padding:8px 14px;border:1px solid var(--foodex-border);border-radius:10px 10px 0 0;text-decoration:none;white-space:nowrap;color:var(--foodex-ink);font-weight:700;font-size:.9rem;background:var(--foodex-surface)}
.arkan-tab[aria-current="page"]{background:var(--foodex-action-green);border-color:var(--foodex-action-green);color:var(--foodex-surface)}
.arkan-kpi-grid{display:grid;grid-template-columns:repeat(8,minmax(0,1fr));gap:10px}
@media(max-width:1400px){.arkan-kpi-grid{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(max-width:767px){.arkan-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.arkan-kpi{border:1px solid var(--foodex-border);border-radius:12px;padding:12px;background:var(--foodex-surface);display:grid;gap:4px;min-width:0}
.arkan-kpi span{color:var(--foodex-muted);font-size:.78rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.arkan-kpi strong{font-size:1.18rem;line-height:1.2;word-break:break-word}
.arkan-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.arkan-fields label{display:grid;gap:6px;font-weight:700;font-size:.88rem}
.arkan-fields input:not([type="checkbox"]),.arkan-fields select,.arkan-fields textarea{width:100%;min-height:42px;min-width:0;padding:8px 12px;border:1px solid var(--foodex-border);border-radius:9px;font:inherit;box-sizing:border-box;background:var(--foodex-surface)}
.arkan-fields .wide{grid-column:1/-1}
@media(max-width:767px){.arkan-fields{grid-template-columns:1fr}}
.arkan-switch-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px;border:1px solid var(--foodex-border);border-radius:10px;background:var(--foodex-background)}
.arkan-switch-row>span{font-weight:700;font-size:.88rem}
.arkan-switch{position:relative;display:inline-flex;align-items:center;width:44px;height:24px;flex:0 0 44px;cursor:pointer}
.arkan-switch input{opacity:0;width:0;height:0;position:absolute}
.arkan-switch-slider{position:absolute;inset:0;background:var(--foodex-border);border-radius:999px;transition:.2s}
.arkan-switch-slider::before{content:"";position:absolute;height:18px;width:18px;left:3px;bottom:3px;background:var(--foodex-surface);border-radius:50%;transition:.2s;box-shadow:0 1px 2px rgba(0,0,0,.2)}
.arkan-switch input:checked + .arkan-switch-slider{background:var(--foodex-action-green)}
.arkan-switch input:checked + .arkan-switch-slider::before{transform:translateX(20px)}
.arkan-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.arkan-actions form{margin:0}
.arkan-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:40px;padding:0 14px;border:1px solid var(--foodex-border);border-radius:9px;background:var(--foodex-surface);color:var(--foodex-ink);text-decoration:none;font:inherit;font-weight:700;font-size:.88rem;cursor:pointer;white-space:nowrap}
.arkan-btn.primary,.foodex-primary{background:var(--foodex-action-green)!important;border-color:var(--foodex-action-green)!important;color:var(--foodex-surface)!important}
.arkan-btn.danger{background:var(--foodex-danger-soft);border-color:var(--foodex-red);color:var(--foodex-danger-text)}
.arkan-notice{padding:12px 14px;border-radius:10px;border:1px solid var(--foodex-green);background:var(--foodex-green-soft);color:var(--foodex-green-dark)}
.arkan-notice.warn{border-color:var(--foodex-orange);background:var(--foodex-orange-soft);color:var(--foodex-ink)}
.arkan-notice.danger{border-color:var(--foodex-red);background:var(--foodex-danger-soft);color:var(--foodex-danger-text)}
.arkan-blocker-list{display:grid;gap:8px;margin-top:8px}
.arkan-blocker-item{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:10px 12px;border-radius:9px;border:1px solid var(--foodex-orange);background:var(--foodex-surface)}
.arkan-blocker-item strong{display:block;font-size:.88rem}
.arkan-blocker-item small{color:var(--foodex-muted)}
.arkan-table-wrap{overflow:auto;max-width:100%}
.arkan-table{width:100%;border-collapse:collapse;font-size:.88rem}
.arkan-table th,.arkan-table td{padding:10px 12px;border-bottom:1px solid var(--foodex-border);text-align:start;vertical-align:middle}
.arkan-table th{background:var(--foodex-background);color:var(--foodex-muted);font-size:.78rem;font-weight:700;white-space:nowrap}
.arkan-table a{color:var(--foodex-green-dark);font-weight:700}
.arkan-badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:999px;font-size:.75rem;font-weight:700;background:var(--foodex-background);color:var(--foodex-ink);border:1px solid var(--foodex-border);white-space:nowrap}
.arkan-badge.ok{background:var(--foodex-green-soft);color:var(--foodex-green-dark);border-color:var(--foodex-green)}
.arkan-badge.warn{background:var(--foodex-orange-soft);color:var(--foodex-ink);border-color:var(--foodex-orange)}
.arkan-badge.err{background:var(--foodex-danger-soft);color:var(--foodex-danger-text);border-color:var(--foodex-red)}
.arkan-menu{position:relative;display:inline-block}
.arkan-menu summary{list-style:none;cursor:pointer;min-width:34px;min-height:34px;display:inline-grid;place-items:center;border:1px solid var(--foodex-border);border-radius:8px;background:var(--foodex-surface);font-weight:900}
.arkan-menu summary::-webkit-details-marker{display:none}
.arkan-menu-panel{position:absolute;inset-inline-end:0;top:100%;z-index:20;min-width:170px;background:var(--foodex-surface);border:1px solid var(--foodex-border);border-radius:10px;box-shadow:0 8px 24px rgba(15,23,42,.12);padding:6px;display:grid;gap:4px}
.arkan-menu-panel a,.arkan-menu-panel button{display:block;width:100%;text-align:start;padding:7px 10px;border:0;border-radius:7px;background:transparent;color:var(--foodex-ink);text-decoration:none;font:inherit;font-size:.85rem;font-weight:700;cursor:pointer}
.arkan-menu-panel a:hover,.arkan-menu-panel button:hover{background:var(--foodex-background)}
.arkan-wizard-steps{display:grid;grid-template-columns:repeat(9,minmax(0,1fr));gap:6px;margin-bottom:14px}
@media(max-width:1200px){.arkan-wizard-steps{grid-template-columns:repeat(3,minmax(0,1fr))}}
.arkan-step-pill{padding:8px;border:1px solid var(--foodex-border);border-radius:9px;text-align:center;font-size:.76rem;font-weight:700;background:var(--foodex-surface);color:var(--foodex-muted)}
.arkan-step-pill.completed{background:var(--foodex-green-soft);border-color:var(--foodex-green);color:var(--foodex-green-dark)}
.arkan-step-pill.in_progress{background:var(--foodex-action-green);border-color:var(--foodex-action-green);color:var(--foodex-surface)}
.arkan-progress-bar{height:10px;border-radius:999px;background:var(--foodex-border);overflow:hidden;margin:10px 0}
.arkan-progress-bar>div{height:100%;background:var(--foodex-action-green);transition:width .3s}
.arkan-pager{display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding-top:12px;font-size:.88rem}
.arkan-pager a{color:var(--foodex-green-dark);font-weight:700}
.arkan-report-controls{display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:12px}
.arkan-report-controls label{display:grid;gap:5px;flex:1 1 140px;min-width:120px;font-weight:700;font-size:.82rem}
.arkan-report-controls select,.arkan-report-controls input{width:100%;min-height:40px;padding:6px 10px;border:1px solid var(--foodex-border);border-radius:8px;font:inherit}
.arkan-modal{border:0;border-radius:14px;padding:0;max-width:640px;width:92vw;box-shadow:0 18px 48px rgba(15,23,42,.22)}
.arkan-modal::backdrop{background:rgba(15,23,42,.4)}
.arkan-modal-body{padding:20px;display:grid;gap:12px}
.arkan-mini{color:var(--foodex-muted);font-size:.82rem}
</style>
</head>
<body>
<div class="foodex-admin-layout" data-arkan-integration="p0">
<aside class="sidebar">@include('admin._sidebar',['navGroups'=>$navGroups,'navContext'=>$navContext,'user'=>$user])</aside>
<main class="foodex-admin-main foodex-admin-page foodex-settings-surface">
@include('admin._global-header')
@include('admin._admin-center-switcher',['active'=>'settings'])
<div class="arkan-workspace">
@php
    $arkanPreviewAvailable = app(\App\Services\Arkan\ArkanOperationalAccess::class)->canRead() || app()->environment('local');
    $diffSummary = $reconciliationReport['nativeComparison']['summary'] ?? [];
    $stockDiffSummary = $reconciliationReport['stockComparison']['summary'] ?? [];
    $priceDiffSummary = $reconciliationReport['priceComparison']['summary'] ?? [];
    $computedTotalDiffs = (int)($diffSummary['discrepancy_customers'] ?? 0) + (int)($stockDiffSummary['differences'] ?? 0) + (int)($stockDiffSummary['unmapped'] ?? 0) + (int)($priceDiffSummary['differences'] ?? 0);
    $totalDiffs = isset($parityActiveDiscrepancyCount) ? (int) $parityActiveDiscrepancyCount : $computedTotalDiffs;
    $tabList = [
        'overview' => 'arkan_integration.tab_overview',
        'connection' => 'arkan_integration.tab_connection',
        'wizard' => 'arkan_integration.tab_wizard',
        'schedules' => 'arkan_integration.tab_schedules',
        'reconciliation' => 'arkan_integration.tab_reconciliation',
        'customers' => 'arkan_integration.tab_customers',
        'catalog' => 'arkan_integration.tab_catalog',
        'representatives' => 'arkan_integration.tab_representatives',
        'reports' => 'arkan_integration.tab_reports',
        'data_integrity' => 'arkan_integration.tab_data_integrity',
        'advanced' => 'arkan_integration.tab_advanced',
    ];
    $effectiveTab = $activeTab === 'discovery' ? 'advanced' : $activeTab;
@endphp

<div class="arkan-header-row">
<div>
<a href="{{ route('admin.settings.index') }}" class="arkan-mini">{{ __('arkan_integration.back') }}</a>
<h1 style="margin:4px 0">{{ __('arkan_integration.title') }}</h1>
<p class="arkan-mini" style="margin:0">{{ __('arkan_integration.b2b_van_rule') }}</p>
@if($state['connection']['mode'] === 'direct_sql')
<p class="arkan-mini">{{ __('arkan_integration.host') }}: {{ $state['connection']['host'] }}</p>
@endif
</div>
<div class="arkan-actions">
<span class="arkan-badge ok">{{ __('arkan_integration.read_only_badge') }}</span>
<a class="arkan-btn" href="{{ route('admin.arkan-integration.diagnostic-report', ['environment' => $state['environment'], 'format' => 'json']) }}">{{ __('arkan_integration.export_json_btn') }}</a>
<a class="arkan-btn" href="{{ route('admin.arkan-integration.diagnostic-report', ['environment' => $state['environment'], 'format' => 'csv']) }}">{{ __('arkan_integration.export_csv_btn') }}</a>
@if($arkanPreviewAvailable)
<a class="arkan-btn" href="{{ route('admin.arkan-integration.preview') }}">{{ __('arkan_operational.preview') }}</a>
@endif
</div>
</div>

<div class="arkan-notice {{ ($gateDiagnostics['approved'] ?? false) ? '' : 'warn' }}" role="status">
<strong>{{ $state['enabled'] ? __('arkan_integration.mode_connection') : __('arkan_integration.mode_native') }}</strong>
@if(!empty($gateDiagnostics['blockers']))
<div class="arkan-blocker-list">
@foreach($gateDiagnostics['blockers'] as $blocker)
<div class="arkan-blocker-item">
<div>
<strong>{{ $blocker['message'] }}</strong>
<small>{{ $blocker['action'] }}</small>
</div>
<span class="arkan-badge {{ $blocker['severity'] === 'danger' ? 'err' : 'warn' }}">{{ $blocker['code'] }}</span>
</div>
@endforeach
</div>
@endif
</div>

@if(session('arkan_status'))<div class="foodex-state arkan-notice" role="status">{{ session('arkan_status') }}</div>@endif
@if(session('arkan_error'))<div class="foodex-state arkan-notice danger" role="alert">{{ session('arkan_error') }}</div>@endif
@if($errors->any())<div class="foodex-state arkan-notice danger" role="alert">{{ $errors->first() }}</div>@endif

<div class="arkan-kpi-grid" aria-label="{{ __('arkan_integration.control_center_title') }}">
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_connection') }}</span><strong>{{ $kpis['connection_ok'] ? __('arkan_integration.status_connected') : __('arkan_integration.status_disconnected') }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_readiness') }}</span><strong>{{ $kpis['readiness_score'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_last_sync') }}</span><strong>{{ $kpis['last_sync'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_next_sync') }}</span><strong>{{ $kpis['next_sync'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_customers') }}</span><strong>{{ $kpis['imported_customers'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_products') }}</span><strong>{{ $kpis['imported_products'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_invoices') }}</span><strong>{{ $kpis['imported_invoices'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_reps') }}</span><strong>{{ $kpis['imported_reps'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_pending_jobs') }}</span><strong>{{ $kpis['pending_jobs'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_running_jobs') }}</span><strong>{{ $kpis['running_jobs'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_failed_jobs') }}</span><strong>{{ $kpis['failed_jobs'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_reconcile_diffs') }}</span><strong>{{ $totalDiffs }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_blocked') }}</span><strong>{{ $kpis['blocked_ops'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_scheduler') }}</span><strong>{{ $kpis['scheduler_healthy'] ? __('arkan_integration.status_healthy') : __('arkan_integration.status_stale') }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.kpi_sync_duration') }}</span><strong>{{ $kpis['sync_duration'] }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.control_state') }}</span><strong>{{ ($operationalControl['paused'] ?? false) ? __('arkan_integration.control_paused') : (($gateDiagnostics['approved'] ?? false) ? __('arkan_integration.status_ready') : __('arkan_integration.status_blocked')) }}</strong></div>
</div>

<nav class="arkan-tabs" aria-label="{{ __('arkan_integration.workspace_tabs') }}">
@foreach($tabList as $slug => $labelKey)
<a class="arkan-tab" href="{{ route('admin.arkan-integration.index', ['tab' => $slug, 'environment' => $state['environment']]) }}" @if($effectiveTab === $slug) aria-current="page" @endif>{{ __($labelKey) }}</a>
@endforeach
<a class="arkan-tab" href="{{ route('admin.arkan-transfer.orders') }}">{{ __('arkan_transfer.nav_orders') }}</a>
<a class="arkan-tab" href="{{ route('admin.arkan-transfer.customers') }}">{{ __('arkan_transfer.nav_customers') }}</a>
<a class="arkan-tab" href="{{ route('admin.arkan-transfer.duplicate-phones') }}">{{ __('arkan_transfer.nav_duplicate_phones') }}</a>
<a class="arkan-tab" href="{{ route('admin.arkan-transfer.driver-assignments') }}">{{ __('arkan_transfer.nav_driver_assignments') }}</a>
</nav>

@if($effectiveTab === 'overview')
<section class="arkan-card">
<div class="arkan-header-row">
<div>
<h2>{{ __('arkan_integration.readiness_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.readiness_last_success') }}: {{ $readiness['last_successful_connection_at'] ?? __('arkan_integration.status_never') }} · {{ __('arkan_integration.readiness_latency') }}: {{ $readiness['latency_ms'] !== null ? $readiness['latency_ms'].'ms' : '—' }}</p>
</div>
<div class="arkan-actions">
<form method="post" action="{{ route('admin.arkan-integration.readiness') }}">
@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="return_tab" value="overview">
<button type="submit" class="arkan-btn primary">{{ __('arkan_integration.readiness_run_btn') }}</button>
</form>
<form method="post" action="{{ route('admin.arkan-integration.control') }}">
@csrf<input type="hidden" name="action" value="{{ ($operationalControl['paused'] ?? false) ? 'resume' : 'pause' }}">
<button type="submit" class="arkan-btn">{{ ($operationalControl['paused'] ?? false) ? __('arkan_integration.control_resume_btn') : __('arkan_integration.control_pause_btn') }}</button>
</form>
<form method="post" action="{{ route('admin.arkan-integration.control') }}">
@csrf<input type="hidden" name="action" value="retry_errors">
<button type="submit" class="arkan-btn">{{ __('arkan_integration.control_retry_errors') }}</button>
</form>
<a class="arkan-btn" href="{{ route('admin.arkan-integration.index', ['tab' => 'wizard']) }}">{{ __('arkan_integration.wizard_start_btn') }}</a>
</div>
</div>
<div class="arkan-table-wrap">
<table class="arkan-table" data-pagination-exempt="bounded-9-readiness-checks">
<thead><tr><th>{{ __('arkan_integration.kpi_readiness') }}</th><th>{{ __('arkan_integration.control_state') }}</th><th>{{ __('arkan_integration.details_btn') }}</th></tr></thead>
<tbody>
@foreach(($readiness['checks'] ?? []) as $checkKey => $check)
<tr>
<td><strong>{{ __('arkan_integration.check_labels.'.$checkKey) }}</strong></td>
<td><span class="arkan-badge {{ ($check['passed'] ?? false) ? 'ok' : 'warn' }}">{{ ($check['passed'] ?? false) ? __('arkan_integration.passed') : __('arkan_integration.failed') }}</span></td>
<td>{{ $check['message'] ?? ($check['warning'] ?? ($check['remediation'] ?? '—')) }}</td>
</tr>
@endforeach
</tbody>
</table>
</div>
</section>

<section class="arkan-card">
<h2>{{ __('arkan_integration.gate_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.gate_desc') }}</p>
<form method="post" action="{{ route('admin.arkan-integration.gate') }}" class="arkan-fields" data-mutation-lock>
@csrf<input type="hidden" name="return_tab" value="overview">
@foreach([
    'real_source_trials_approved' => ['gate_label_trials', 'real_source_trials'],
    'scheduled_apply_approved' => ['gate_label_scheduled_apply', 'scheduled_apply'],
    'native_materialization_approved' => ['gate_label_materialization', 'native_materialization'],
    'runtime_authority_approved' => ['gate_label_runtime_authority', 'runtime_authority'],
    'shared_hosting_cron_approved' => ['gate_label_shared_cron', 'shared_hosting_cron'],
] as $inputName => [$labelKey, $gateKey])
<div class="arkan-switch-row wide">
<span>{{ __('arkan_integration.'.$labelKey) }} <small class="arkan-mini">({{ $gateDiagnostics['gates'][$gateKey]['source'] ?? 'locked' }})</small></span>
<label class="arkan-switch">
<input type="checkbox" name="{{ $inputName }}" value="1" @checked($gateDiagnostics['gates'][$gateKey]['db_approved'] ?? false)>
<span class="arkan-switch-slider"></span>
</label>
</div>
@endforeach
<div class="arkan-actions wide">
<button type="submit" name="gate_action" value="update" class="arkan-btn primary">{{ __('arkan_integration.gate_approve_btn') }}</button>
<button type="submit" name="gate_action" value="revoke_all" class="arkan-btn danger">{{ __('arkan_integration.gate_revoke_btn') }}</button>
</div>
</form>
</section>

@elseif($effectiveTab === 'connection')
<section class="arkan-card">
<h2>{{ __('arkan_integration.configuration') }}</h2>
<form action="{{ route('admin.arkan-integration.index') }}" method="get" class="arkan-actions" style="margin-bottom:12px">
<input type="hidden" name="tab" value="connection">
<label>{{ __('arkan_integration.environment') }}
<select name="environment">
<option value="local" @selected($state['environment']==='local')>{{ __('arkan_integration.local') }}</option>
<option value="production" @selected($state['environment']==='production')>{{ __('arkan_integration.production') }}</option>
</select></label>
<button class="arkan-btn primary" type="submit">{{ __('arkan_integration.view_environment') }}</button>
</form>
<form action="{{ route('admin.arkan-integration.update') }}" method="post" class="arkan-fields" data-mutation-lock>
@csrf @method('PUT')
<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<div class="arkan-switch-row wide"><span>{{ __('arkan_integration.enabled') }}</span><label class="arkan-switch"><input type="checkbox" name="enabled" value="1" @checked($state['enabled'])><span class="arkan-switch-slider"></span></label></div>
<label>{{ __('arkan_integration.method') }}
<select name="mode" required>
<option value="direct_sql" @selected($state['connection']['mode']==='direct_sql')>{{ __('arkan_integration.direct_sql') }}</option>
<option value="connector_api" @selected($state['connection']['mode']==='connector_api')>{{ __('arkan_integration.connector_api') }}</option>
</select></label>
<label>{{ __('arkan_integration.host') }}<input name="host" autocomplete="off" maxlength="160" value="{{ old('host',$state['connection']['host']) }}"></label>
<label>{{ __('arkan_integration.port') }}<input name="port" type="number" min="1" max="65535" required value="{{ old('port',$state['connection']['port']) }}"></label>
<label>{{ __('arkan_integration.database') }}<input name="database" maxlength="128" value="{{ old('database',$state['connection']['database']) }}"></label>
<label>{{ __('arkan_integration.username') }}<input name="username" autocomplete="off" maxlength="128" value="{{ old('username',$state['connection']['username']) }}"></label>
<label>{{ __('arkan_integration.password') }}<input name="password" type="password" autocomplete="new-password" maxlength="500" value=""></label>
<label>{{ __('arkan_integration.endpoint') }}<input name="endpoint" type="url" maxlength="500" value="{{ old('endpoint',$state['connection']['endpoint']) }}"></label>
<label>{{ __('arkan_integration.token') }}<input name="token" type="password" autocomplete="new-password" maxlength="500" value=""></label>
<div class="arkan-switch-row wide"><span>{{ __('arkan_integration.trust_server_certificate') }}</span><label class="arkan-switch"><input type="checkbox" name="trust_server_certificate" value="1" @checked($state['connection']['trust_server_certificate'] ?? false)><span class="arkan-switch-slider"></span></label></div>
@if($state['connection']['trust_server_certificate'] ?? false)<div class="arkan-notice warn wide" role="alert">{{ __('arkan_integration.trust_server_certificate_warning') }}</div>@endif
<div class="arkan-switch-row"><span>{{ __('arkan_integration.enable_customers') }}</span><label class="arkan-switch"><input type="checkbox" name="customers_enabled" value="1" @checked($state['customers_enabled'])><span class="arkan-switch-slider"></span></label></div>
<div class="arkan-switch-row"><span>{{ __('arkan_integration.enable_products') }}</span><label class="arkan-switch"><input type="checkbox" name="products_enabled" value="1" @checked($state['products_enabled'])><span class="arkan-switch-slider"></span></label></div>
<div class="arkan-switch-row"><span>{{ __('arkan_integration.enable_reps') }}</span><label class="arkan-switch"><input type="checkbox" name="representatives_enabled" value="1" @checked($state['representatives_enabled'])><span class="arkan-switch-slider"></span></label></div>
<div class="arkan-switch-row"><span>{{ __('arkan_integration.enable_assignments') }}</span><label class="arkan-switch"><input type="checkbox" name="assignments_enabled" value="1" @checked($state['assignments_enabled'])><span class="arkan-switch-slider"></span></label></div>
<label>{{ __('arkan_integration.allocation_percent_label') }}<input name="stock_allocation_percent" type="number" min="0" max="100" required value="{{ $state['stock_allocation_percent'] }}"></label>
<div class="arkan-switch-row"><span>{{ __('arkan_integration.price_authority') }}</span><label class="arkan-switch"><input type="checkbox" name="price_authority_enabled" value="1" @checked($state['price_authority_enabled'])><span class="arkan-switch-slider"></span></label></div>
<div class="arkan-switch-row wide"><span>{{ __('arkan_integration.stock_authority') }}</span><label class="arkan-switch"><input type="checkbox" name="stock_authority_enabled" value="1" @checked($state['stock_authority_enabled'])><span class="arkan-switch-slider"></span></label></div>
<label class="wide">{{ __('arkan_integration.canonical_warehouse') }}
<select name="canonical_warehouse_source_key">
<option value="" @selected(($canonicalWarehouseKey ?? '') === '')>{{ __('arkan_integration.canonical_warehouse_none') }}</option>
@foreach($canonicalWarehouses ?? [] as $wh)
<option value="{{ $wh['source_key'] }}" @selected(($canonicalWarehouseKey ?? '') === $wh['source_key'])>{{ $wh['name'] }}@if($wh['code']) ({{ $wh['code'] }})@endif — {{ __('arkan_integration.canonical_warehouse_source') }}: {{ $wh['source_key'] }} · #{{ $wh['warehouse_id'] }}</option>
@endforeach
</select></label>
@if($canonicalWarehouseWarning ?? false)<div class="arkan-notice warn wide" role="alert">{{ __('arkan_integration.canonical_warehouse_warning') }}</div>@endif
<div class="arkan-switch-row wide"><span>{{ __('arkan_integration.integrated_b2b_offers_disabled') }}</span><label class="arkan-switch"><input type="checkbox" name="integrated_b2b_offers_disabled" value="1" @checked($state['integrated_b2b_offers_disabled'] ?? true)><span class="arkan-switch-slider"></span></label></div>
<p class="wide arkan-mini">{{ __('arkan_integration.secret_help') }}</p>
<div class="arkan-actions wide">
<button type="submit" class="arkan-btn primary">{{ __('arkan_integration.save') }}</button>
</div>
</form>
<hr style="border:0;border-top:1px solid var(--foodex-border);margin:16px 0">
<div class="arkan-actions">
<form method="post" action="{{ route('admin.arkan-integration.test') }}">@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.test') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.schema') }}">@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><button class="arkan-btn" type="submit">{{ __('arkan_integration.schema') }}</button></form>
</div>
@if(session('arkan_probe'))<div class="arkan-notice" role="status" style="margin-top:10px"><strong>{{ __('arkan_integration.probe_succeeded') }}</strong> · {{ session('arkan_probe.database') }} ({{ session('arkan_probe.mode') }})</div>@endif
@if(session()->has('arkan_schema'))
<div class="arkan-table-wrap" style="margin-top:10px"><table class="arkan-table" data-pagination-exempt="bounded-schema-preview"><thead><tr><th>{{ __('arkan_integration.table') }}</th><th>{{ __('arkan_integration.columns') }}</th></tr></thead><tbody>@foreach(session('arkan_schema') as $table)<tr><td><code>{{ $table['name'] }}</code></td><td>{{ collect($table['columns'])->pluck('name')->implode(', ') }}</td></tr>@endforeach</tbody></table></div>
@endif
</section>

@elseif($effectiveTab === 'wizard')
<section class="arkan-card">
<h2>{{ __('arkan_integration.wizard_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.wizard_desc') }}</p>
<div class="arkan-wizard-steps">
@foreach($wizardSteps as $wStep)
@php($wState = $wizardRun['step_states'][$wStep] ?? 'pending')
<div class="arkan-step-pill {{ $wState }}">{{ __('arkan_integration.wizard_steps.'.$wStep) }}</div>
@endforeach
</div>
<div class="arkan-progress-bar"><div style="width:{{ (float)($wizardRun['progress_percent'] ?? 0) }}%"></div></div>
<p class="arkan-mini">{{ (float)($wizardRun['progress_percent'] ?? 0) }}% · {{ (int)($wizardRun['processed_records'] ?? 0) }} / {{ (int)($wizardRun['total_records'] ?? 0) }} · {{ __('arkan_integration.jobs_error') }}: {{ (int)($wizardRun['failed_records'] ?? 0) }}</p>
<div class="arkan-actions" style="margin-bottom:14px">
<form method="post" action="{{ route('admin.arkan-integration.wizard') }}">@csrf
<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<input type="hidden" name="wizard_action" value="start">
<select name="store_id" style="min-height:40px;border:1px solid var(--foodex-border);border-radius:9px;padding:0 10px">@foreach($b2bStores as $store)<option value="{{ $store->id }}">{{ $store->name }}</option>@endforeach</select>
<select name="catalog_id" style="min-height:40px;border:1px solid var(--foodex-border);border-radius:9px;padding:0 10px">@foreach($catalogs as $catalog)<option value="{{ $catalog->id }}">{{ $catalog->name }}</option>@endforeach</select>
<select name="unit_id" style="min-height:40px;border:1px solid var(--foodex-border);border-radius:9px;padding:0 10px">@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach</select>
<button type="submit" class="arkan-btn primary">{{ __('arkan_integration.wizard_start_btn') }}</button>
</form>
@if($wizardRun)
<form method="post" action="{{ route('admin.arkan-integration.wizard') }}">@csrf<input type="hidden" name="run_id" value="{{ $wizardRun['id'] }}"><input type="hidden" name="wizard_action" value="step"><input type="hidden" name="step" value="{{ $wizardRun['current_step'] }}"><button type="submit" class="arkan-btn primary">{{ __('arkan_integration.wizard_next_step_btn') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.wizard') }}">@csrf<input type="hidden" name="run_id" value="{{ $wizardRun['id'] }}"><input type="hidden" name="wizard_action" value="pause"><button type="submit" class="arkan-btn">{{ __('arkan_integration.wizard_pause_btn') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.wizard') }}">@csrf<input type="hidden" name="run_id" value="{{ $wizardRun['id'] }}"><input type="hidden" name="wizard_action" value="resume"><button type="submit" class="arkan-btn">{{ __('arkan_integration.wizard_resume_btn') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.wizard') }}">@csrf<input type="hidden" name="run_id" value="{{ $wizardRun['id'] }}"><input type="hidden" name="wizard_action" value="retry"><button type="submit" class="arkan-btn">{{ __('arkan_integration.wizard_retry_btn') }}</button></form>
@endif
</div>
<div class="arkan-table-wrap">
<table class="arkan-table" data-pagination-exempt="bounded-wizard-entities">
<thead><tr><th>{{ __('arkan_integration.wizard_entity') }}</th><th>{{ __('arkan_integration.wizard_source_table') }}</th><th>{{ __('arkan_integration.wizard_available') }}</th><th>{{ __('arkan_integration.wizard_new') }}</th><th>{{ __('arkan_integration.wizard_existing') }}</th><th>{{ __('arkan_integration.wizard_conflicts') }}</th></tr></thead>
<tbody>
@foreach($previewCounts as $entity => $row)
<tr><td><strong>{{ $entity }}</strong></td><td><code>{{ $row['source_table'] }}</code></td><td>{{ $row['available'] }}</td><td>{{ $row['new'] }}</td><td>{{ $row['existing'] }}</td><td>{{ $row['conflicts'] }}</td></tr>
@endforeach
</tbody>
</table>
</div>
</section>

@elseif($effectiveTab === 'schedules')
<section class="arkan-card">
<h2>{{ __('arkan_integration.schedule_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.schedule_description') }}</p>
<form method="post" action="{{ route('admin.arkan-integration.schedules.update') }}" class="arkan-fields" data-mutation-lock>
@csrf @method('PUT')
<label>{{ __('arkan_integration.environment') }}<select name="environment" required>@foreach(['local','production'] as $env)<option value="{{ $env }}" @selected(old('environment',$selectedSchedule->environment ?? $state['environment'])===$env)>{{ __('arkan_integration.'.$env) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_domain') }}<select name="domain" required>@foreach(\App\Services\Arkan\ArkanSyncScheduleService::DOMAINS as $domain)<option value="{{ $domain }}" @selected(old('domain',$selectedSchedule->domain ?? 'customers')===$domain)>{{ __('arkan_integration.domain_names.'.$domain) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_store') }}<select name="store_id" required>@foreach($b2bStores as $store)<option value="{{ $store->id }}" @selected((int)old('store_id',$selectedSchedule->store_id ?? 0)===(int)$store->id)>{{ $store->name }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.schedule_interval') }}<select name="interval_minutes" required>@foreach($scheduleOptions as $minutes)<option value="{{ $minutes }}" @selected((int)old('interval_minutes',$selectedSchedule->interval_minutes ?? 60)===$minutes)>{{ __('arkan_integration.interval_options.'.$minutes) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.schedule_first_run') }}<input type="datetime-local" name="first_run_at" value="{{ old('first_run_at','') }}"></label>
<label>{{ __('arkan_integration.schedule_mode') }}<select name="mode" required>@foreach(['preview','apply'] as $mode)<option value="{{ $mode }}" @selected(old('mode',$selectedSchedule->mode ?? 'preview')===$mode)>{{ __('arkan_integration.run_modes.'.$mode) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_catalog') }}<select name="catalog_id"><option value="">{{ __('arkan_integration.schedule_not_required') }}</option>@foreach($catalogs as $catalog)<option value="{{ $catalog->id }}" @selected((int)old('catalog_id',$selectedSchedule->catalog_id ?? 0)===(int)$catalog->id)>{{ $catalog->name }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_unit') }}<select name="unit_id"><option value="">{{ __('arkan_integration.schedule_not_required') }}</option>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected((int)old('unit_id',$selectedSchedule->unit_id ?? 0)===(int)$unit->id)>{{ $unit->name }}</option>@endforeach</select></label>
<div class="arkan-switch-row wide"><span>{{ __('arkan_integration.schedule_enabled') }}</span><label class="arkan-switch"><input type="checkbox" name="enabled" value="1" @checked(old('enabled',$selectedSchedule->enabled ?? false))><span class="arkan-switch-slider"></span></label></div>
<div class="arkan-actions wide"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.schedule_save') }}</button></div>
</form>
</section>
<section class="arkan-card">
<h2>{{ __('arkan_integration.schedule_list') }}</h2>
@if($schedules->isEmpty())<p>{{ __('arkan_integration.schedule_empty') }}</p>@else
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="server-paginated-arkan-schedules">
<thead><tr><th>{{ __('arkan_integration.select_domain') }}</th><th>{{ __('arkan_integration.environment') }}</th><th>{{ __('arkan_integration.select_store') }}</th><th>{{ __('arkan_integration.schedule_interval') }}</th><th>{{ __('arkan_integration.schedule_mode') }}</th><th>{{ __('arkan_integration.schedule_state') }}</th><th>{{ __('arkan_integration.schedule_next') }}</th><th>{{ __('arkan_integration.schedule_actions') }}</th></tr></thead>
<tbody>@foreach($schedules as $schedule)
<tr>
<td>{{ __('arkan_integration.domain_names.'.$schedule->domain) }}</td><td>{{ __('arkan_integration.'.$schedule->environment) }}</td><td>{{ $schedule->store_name }}</td><td>{{ __('arkan_integration.interval_options.'.$schedule->interval_minutes) }}</td><td>{{ __('arkan_integration.run_modes.'.$schedule->mode) }}</td><td>{{ __('arkan_integration.schedule_status.'.$schedule->last_status) }}</td><td>{{ $schedule->next_due_at ? \Carbon\CarbonImmutable::parse($schedule->next_due_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') : __('arkan_integration.schedule_not_due') }}</td>
<td><details class="arkan-menu"><summary aria-label="{{ __('arkan_integration.actions_menu') }}">⋮</summary><div class="arkan-menu-panel"><a href="{{ route('admin.arkan-integration.index', ['tab'=>'schedules','edit'=>$schedule->id,'schedule_page'=>$schedules->currentPage()]) }}">{{ __('arkan_integration.schedule_edit') }}</a></div></details></td>
</tr>
@endforeach</tbody></table></div>
<div class="arkan-pager">@if($schedules->onFirstPage())<span>{{ __('arkan_integration.pager_first') }}</span>@else<a href="{{ $schedules->previousPageUrl() }}">{{ __('arkan_integration.pager_previous') }}</a>@endif <span>{{ $schedules->currentPage() }} / {{ $schedules->lastPage() }}</span> @if($schedules->hasMorePages())<a href="{{ $schedules->nextPageUrl() }}">{{ __('arkan_integration.pager_next') }}</a>@else<span>{{ __('arkan_integration.pager_last') }}</span>@endif</div>
@endif
</section>

@elseif($effectiveTab === 'reconciliation')
<section class="arkan-card">
<div class="arkan-header-row">
<div>
<h2>{{ __('arkan_integration.reconcile_customer_title') }}</h2>
<p class="arkan-mini"><span class="arkan-badge ok">{{ __('arkan_integration.parity_authority_badge') }}</span>@if(!empty($reconciliationStale)) · <span class="arkan-badge warn">{{ $reconciliationReport === null ? 'SNAPSHOT UNAVAILABLE' : 'SNAPSHOT STALE' }}</span>@endif · {{ __('arkan_integration.parity_coverage') }}: <strong>{{ $reportCoverage['verified'] ?? 0 }}/{{ $reportCoverage['total'] ?? 0 }} ({{ $reportCoverage['coverage_pct'] ?? 0 }}%)</strong> · {{ __('arkan_integration.parity_blocked') }}: <strong>{{ $reportCoverage['blocked'] ?? 0 }}</strong>@if(!empty($parityHistory['current'])) · {{ __('arkan_integration.parity_match_rate') }}: <strong>{{ $parityHistory['current']->match_rate_pct }}%</strong>@endif</p>
</div>
<div class="arkan-actions">
<form method="post" action="{{ route('admin.arkan-integration.corrective-resync') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="resync_action" value="reconcile_now"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.parity_run_full') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.corrective-resync') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="resync_action" value="execute"><input type="hidden" name="scope" value="pricing"><button class="arkan-btn" type="submit">{{ __('arkan_integration.parity_sync_prices') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.corrective-resync') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="resync_action" value="execute"><input type="hidden" name="scope" value="stock"><button class="arkan-btn" type="submit">{{ __('arkan_integration.parity_sync_stock') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.corrective-resync') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="resync_action" value="plan"><button class="arkan-btn" type="submit">{{ __('arkan_integration.parity_generate_plan') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.corrective-resync') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="resync_action" value="execute"><button class="arkan-btn" type="submit">{{ __('arkan_integration.parity_execute_resync') }}</button></form>
<a class="arkan-btn" href="{{ route('admin.arkan-integration.parity-diagnostic-json', ['environment' => $state['environment']]) }}">{{ __('arkan_integration.parity_download_json') }}</a>
<a class="arkan-btn primary" href="{{ route('admin.arkan-diagnostics.index', ['environment' => $state['environment']]) }}">{{ __('arkan_integration.diag_center_title') }}</a>
@if($arkanPreviewAvailable)<a class="arkan-btn" href="{{ route('admin.arkan-integration.reconciliation', ['environment' => $state['environment']]) }}">{{ __('arkan_integration.reconcile_open_full') }}</a>@endif
<a class="arkan-btn" href="{{ route('admin.arkan-integration.diagnostic-report', ['environment' => $state['environment'], 'format' => 'csv']) }}">{{ __('arkan_integration.export_csv_btn') }}</a>
</div>
</div>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-reconciliation-rows">
<thead><tr><th>{{ __('arkan_integration.customer_name') }}</th><th>{{ __('arkan_integration.source_value') }}</th><th>{{ __('arkan_integration.native_value') }}</th><th>{{ __('arkan_integration.difference') }}</th><th>{{ __('arkan_integration.reason') }}</th><th>{{ __('arkan_integration.control_state') }}</th></tr></thead>
<tbody>@forelse(array_slice($reconciliationReport['nativeComparison']['rows'] ?? [], 0, 100) as $row)
<tr><td>{{ $row['name'] }}</td><td>{{ $row['source_balance'] }}</td><td>{{ $row['native_balance'] ?? '—' }}</td><td>{{ $row['balance_diff'] ?? '—' }}</td><td>{{ implode(', ', $row['reasons'] ?? []) ?: '—' }}</td><td><span class="arkan-badge {{ $row['status']==='matched' ? 'ok' : 'warn' }}">{{ __('arkan_integration.reconciliation_status_'. $row['status']) }}</span></td></tr>
@empty<tr><td colspan="6">{{ __('arkan_integration.no_records') }}</td></tr>@endforelse</tbody></table></div>
</section>

@elseif($effectiveTab === 'customers')
<section class="arkan-card">
<div class="arkan-header-row">
<h2>{{ __('arkan_integration.tab_customers') }}</h2>
@if($arkanPreviewAvailable)<a class="arkan-btn primary" href="{{ route('admin.arkan-integration.customer-ledger') }}">{{ __('arkan_integration.reconcile_open_ledger') }}</a>@endif
</div>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-customer-examples">
<thead><tr><th>{{ __('arkan_integration.customer_name') }}</th><th>{{ __('arkan_integration.source_value') }}</th><th>{{ __('arkan_integration.native_value') }}</th><th>{{ __('arkan_integration.difference') }}</th></tr></thead>
<tbody>@forelse(array_slice($reconciliationReport['nativeComparison']['rows'] ?? [], 0, 100) as $row)
<tr><td>{{ $row['name'] }}</td><td>{{ $row['source_credit_limit'] ?? '—' }}</td><td>{{ $row['native_credit_limit'] ?? '—' }}</td><td>{{ $row['credit_limit_diff'] ?? '—' }}</td></tr>
@empty<tr><td colspan="4">{{ __('arkan_integration.no_records') }}</td></tr>@endforelse</tbody></table></div>
</section>

@elseif($effectiveTab === 'catalog')
<section class="arkan-card">
<h2>{{ __('arkan_integration.stock_view_status') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.allocation_percent_label') }}: <strong>{{ $state['stock_allocation_percent'] }}%</strong></p>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-stock-comparison">
<thead><tr><th>ID</th><th>Store</th><th>{{ __('arkan_integration.source_value') }}</th><th>{{ __('arkan_integration.native_value') }}</th><th>{{ __('arkan_integration.difference') }}</th><th>{{ __('arkan_integration.control_state') }}</th></tr></thead> {{-- localization-gate: allow — technical table column identifiers --}}
<tbody>@forelse(array_slice($reconciliationReport['stockComparison']['rows'] ?? [], 0, 100) as $s)
<tr><td>{{ $s['source_item_id'] }}</td><td>{{ $s['source_location_id'] }}</td><td>{{ $s['source_qty'] }}</td><td>{{ $s['native_qty'] ?? '—' }}</td><td>{{ $s['diff'] ?? '—' }}</td><td><span class="arkan-badge {{ $s['status']==='matched' ? 'ok' : 'warn' }}">{{ __('arkan_integration.reconciliation_status_'. $s['status']) }}</span></td></tr>
@empty<tr><td colspan="6">{{ __('arkan_integration.no_records') }}</td></tr>@endforelse</tbody></table></div>
</section>
<section class="arkan-card">
<h2>{{ __('arkan_integration.reconcile_price_title') }}</h2>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-price-comparison">
<thead><tr><th>SKU</th><th>{{ __('arkan_integration.source_value') }}</th><th>{{ __('arkan_integration.native_value') }}</th><th>{{ __('arkan_integration.difference') }}</th></tr></thead>
<tbody>@forelse(array_slice($reconciliationReport['priceComparison']['rows'] ?? [], 0, 100) as $p)
<tr><td>{{ $p['sku'] }}</td><td>{{ $p['source_price'] }}</td><td>{{ $p['native_price'] ?? '—' }}</td><td>{{ $p['diff'] ?? '—' }}</td></tr>
@empty<tr><td colspan="4">{{ __('arkan_integration.no_records') }}</td></tr>@endforelse</tbody></table></div>
</section>

@elseif($effectiveTab === 'representatives')
<section class="arkan-card">
<div class="arkan-header-row">
<h2>{{ __('arkan_integration.rep_people') }}</h2>
<a class="arkan-btn primary" href="{{ route('admin.b2b.module', ['module' => 'drivers']) }}">{{ __('arkan_integration.manage_rep_drivers') }}</a>
</div>
@if($representativeRows->isEmpty())<p>{{ __('arkan_integration.rep_empty') }}</p>@else
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-reps">
<thead><tr><th>{{ __('arkan_integration.rep_name') }}</th><th>ID</th><th>{{ __('arkan_integration.control_state') }}</th></tr></thead>
<tbody>@foreach($representativeRows as $rep)<tr><td>{{ $rep->name }}</td><td>{{ $rep->code ?? '—' }}</td><td><span class="arkan-badge {{ $rep->is_active_at_import ? 'ok' : 'warn' }}">{{ $rep->is_active_at_import ? __('arkan_integration.control_active') : __('arkan_integration.control_paused') }}</span></td></tr>@endforeach</tbody></table></div>
@endif
</section>
<section class="arkan-card">
<h2>{{ __('arkan_integration.rep_recent') }}</h2>
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-last-25-assignments">
<thead><tr><th>{{ __('arkan_integration.customer_name') }}</th><th>{{ __('arkan_integration.rep_name') }}</th><th>{{ __('arkan_integration.observed_at') }}</th></tr></thead>
<tbody>@forelse($assignmentRows as $entry)<tr><td>{{ $entry->customer_name }}</td><td>{{ $entry->representative_name ?? __('arkan_integration.unassigned') }}</td><td>{{ $entry->observed_at }}</td></tr>@empty<tr><td colspan="3">{{ __('arkan_integration.rep_empty') }}</td></tr>@endforelse</tbody></table></div>
</section>

@elseif($effectiveTab === 'reports')
<section class="arkan-card">
<h2>{{ __('arkan_integration.report_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.report_description') }} · {{ __('arkan_integration.schedule_timezone') }}</p>
<form method="get" action="{{ route('admin.arkan-integration.index') }}" class="arkan-report-controls">
<input type="hidden" name="tab" value="reports">
<label>{{ __('arkan_integration.environment') }}<select name="report_environment"><option value="">{{ __('arkan_integration.report_all') }}</option>@foreach(['local','production'] as $env)<option value="{{ $env }}" @selected(request('report_environment')===$env)>{{ __('arkan_integration.'.$env) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_domain') }}<select name="report_domain"><option value="">{{ __('arkan_integration.report_all') }}</option>@foreach(\App\Services\Arkan\ArkanSyncScheduleService::DOMAINS as $domain)<option value="{{ $domain }}" @selected(request('report_domain')===$domain)>{{ __('arkan_integration.domain_names.'.$domain) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.report_status') }}<select name="report_status"><option value="">{{ __('arkan_integration.report_all') }}</option>@foreach(['running','completed','failed'] as $status)<option value="{{ $status }}" @selected(request('report_status')===$status)>{{ __('arkan_integration.run_status.'.$status) }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.report_from') }}<input type="date" name="report_from" value="{{ request('report_from') }}"></label>
<label>{{ __('arkan_integration.report_to') }}<input type="date" name="report_to" value="{{ request('report_to') }}"></label>
<button class="arkan-btn primary" type="submit">{{ __('arkan_integration.report_filter') }}</button>
</form>
<div class="arkan-kpi-grid" style="grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:12px" aria-label="{{ __('arkan_integration.report_summary') }}">
<div class="arkan-kpi"><span>{{ __('arkan_integration.report_total') }}</span><strong>{{ $reportCounts->sum() }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.run_status.completed') }}</span><strong>{{ $reportCounts->get('completed', 0) }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.run_status.failed') }}</span><strong>{{ $reportCounts->get('failed', 0) }}</strong></div>
<div class="arkan-kpi"><span>{{ __('arkan_integration.run_status.running') }}</span><strong>{{ $reportCounts->get('running', 0) }}</strong></div>
</div>
@if($reportRuns->isEmpty())<p>{{ __('arkan_integration.no_runs') }}</p>@else
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="server-paginated-arkan-sync-report">
<thead><tr><th>{{ __('arkan_integration.report_start') }}</th><th>{{ __('arkan_integration.select_domain') }}</th><th>{{ __('arkan_integration.environment') }}</th><th>{{ __('arkan_integration.select_store') }}</th><th>{{ __('arkan_integration.schedule_mode') }}</th><th>{{ __('arkan_integration.report_status') }}</th><th>{{ __('arkan_integration.report_records') }}</th><th>{{ __('arkan_integration.report_created') }}</th><th>{{ __('arkan_integration.report_conflicts') }}</th><th>{{ __('arkan_integration.report_finish') }}</th></tr></thead>
<tbody>@foreach($reportRuns as $run)
@php($totals = json_decode((string)($run->summary ?? '{}'), true) ?: [])
<tr>
<td>{{ \Carbon\CarbonImmutable::parse($run->created_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') }}</td>
<td>{{ __('arkan_integration.domain_names.'.$run->domain) }}</td><td>{{ __('arkan_integration.'.$run->environment) }}</td><td>{{ $run->store_name ?? __('arkan_integration.report_legacy_store') }}</td><td>{{ __('arkan_integration.run_modes.'.$run->mode) }}</td><td>{{ __('arkan_integration.run_status.'.$run->status) }}</td><td>{{ (int)($totals['read'] ?? 0) }}</td><td>{{ (int)($totals['created'] ?? 0) }}</td><td>{{ (int)($totals['conflicts'] ?? 0) }}</td><td>{{ \Carbon\CarbonImmutable::parse($run->updated_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') }}</td>
</tr>@endforeach</tbody></table></div>
<div class="arkan-pager">@if($reportRuns->onFirstPage())<span>{{ __('arkan_integration.pager_first') }}</span>@else<a href="{{ $reportRuns->previousPageUrl() }}">{{ __('arkan_integration.pager_previous') }}</a>@endif <span>{{ $reportRuns->currentPage() }} / {{ $reportRuns->lastPage() }}</span> @if($reportRuns->hasMorePages())<a href="{{ $reportRuns->nextPageUrl() }}">{{ __('arkan_integration.pager_next') }}</a>@else<span>{{ __('arkan_integration.pager_last') }}</span>@endif</div>
@endif
</section>

@elseif($effectiveTab === 'data_integrity')
<section class="arkan-card" data-arkan-data-integrity>
<h2>{{ __('arkan_integration.arabic_repair_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.arabic_repair_subtitle') }}</p>
<div class="arkan-actions" style="margin:12px 0">
<form method="post" action="{{ route('admin.arkan-integration.arabic-repair') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="repair_action" value="scan"><button class="arkan-btn" type="submit">{{ __('arkan_integration.arabic_repair_scan') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.arabic-repair') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="repair_action" value="start"><button class="arkan-btn primary" type="submit">{{ __('arkan_integration.arabic_repair_start') }}</button></form>
@if($arabicRepairRun)
<form method="post" action="{{ route('admin.arkan-integration.arabic-repair') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="run_id" value="{{ $arabicRepairRun['id'] }}"><input type="hidden" name="repair_action" value="pause"><button class="arkan-btn" type="submit">{{ __('arkan_integration.wizard_pause_btn') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.arabic-repair') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="run_id" value="{{ $arabicRepairRun['id'] }}"><input type="hidden" name="repair_action" value="resume"><button class="arkan-btn" type="submit">{{ __('arkan_integration.wizard_resume_btn') }}</button></form>
<form method="post" action="{{ route('admin.arkan-integration.arabic-repair') }}" data-mutation-lock>@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}"><input type="hidden" name="run_id" value="{{ $arabicRepairRun['id'] }}"><input type="hidden" name="repair_action" value="cancel"><button class="arkan-btn" type="submit">{{ __('arkan_integration.arabic_repair_cancel') }}</button></form>
@endif
<a class="arkan-btn" href="{{ route('admin.arkan-integration.arabic-repair.report', ['environment' => $state['environment']]) }}">{{ __('arkan_integration.arabic_repair_export') }}</a>
</div>
@if($arabicScan)
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-domain-summary">
<thead><tr><th>{{ __('arkan_integration.select_domain') }}</th><th>{{ __('arkan_integration.arabic_repair_checked') }}</th><th>{{ __('arkan_integration.arabic_repair_corrupted') }}</th></tr></thead>
<tbody>@foreach(($arabicScan['domains'] ?? []) as $d => $info)
<tr><td>{{ $d }}</td><td>{{ (int)($info['checked'] ?? 0) }}</td><td>{{ (int)($info['corrupted'] ?? 0) }}</td></tr>
@endforeach</tbody></table></div>
@endif
@if($arabicRepairRun)
<p class="arkan-mini" id="arkan-arabic-repair-status" data-status-url="{{ route('admin.arkan-integration.arabic-repair.status', ['environment' => $state['environment']]) }}" data-run-status="{{ $arabicRepairRun['status'] }}" style="margin-top:10px">{{ __('arkan_integration.report_status') }}: <strong>{{ $arabicRepairRun['status'] }}</strong> · {{ __('arkan_integration.arabic_repair_repaired') }}: <strong>{{ (int)($arabicRepairRun['repaired'] ?? 0) }}</strong> · {{ __('arkan_integration.arabic_repair_remaining') }}: <strong>{{ (int)($arabicRepairRun['remaining'] ?? max(0, (int)($arabicRepairRun['total_candidates'] ?? 0) - (int)($arabicRepairRun['processed'] ?? 0))) }}</strong> · {{ __('arkan_integration.arabic_repair_failed') }}: <strong>{{ (int)($arabicRepairRun['failed'] ?? 0) }}</strong> · {{ __('arkan_integration.arabic_repair_unresolved') }}: <strong>{{ (int)($arabicRepairRun['unresolved'] ?? 0) }}</strong></p>
<script>
(function(){
  const el = document.getElementById('arkan-arabic-repair-status');
  if (!el) return;
  let polls = 0;
  let delayMs = 5000;
  const status = el.dataset.runStatus;
  if (status !== 'queued' && status !== 'running') return;
  const tick = async () => {
    if (polls >= 24) return;
    polls++;
    try {
      const res = await fetch(el.dataset.statusUrl, { headers: { 'Accept': 'application/json' } });
      if (res.status === 429) {
        const retryAfter = parseInt(res.headers.get('Retry-After') || '15', 10);
        delayMs = Math.max(5000, (Number.isFinite(retryAfter) ? retryAfter : 15) * 1000);
        setTimeout(tick, delayMs);
        return;
      }
      if (!res.ok) return;
      const data = await res.json();
      if (data.run && (data.run.status === 'completed' || data.run.status === 'cancelled' || data.run.status === 'paused')) {
        window.location.reload();
        return;
      }
    } catch (_) {}
    delayMs = Math.min(30000, Math.round(delayMs * 1.25));
    setTimeout(tick, delayMs);
  };
  setTimeout(tick, delayMs);
})();
</script>
@endif
</section>

@else
<section class="arkan-card" data-arkan-discovery>
<h2>{{ __('arkan_integration.discovery_title') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.discovery_description') }}</p>
<div class="arkan-notice" role="note">{{ __('arkan_integration.discovery_privacy') }}</div>
<form method="post" action="{{ route('admin.arkan-integration.discovery') }}" class="arkan-actions" style="margin-top:12px" data-mutation-lock>
@csrf
<label>{{ __('arkan_integration.environment') }}<select name="environment" required><option value="local" @selected($state['environment']==='local')>{{ __('arkan_integration.local') }}</option><option value="production" @selected($state['environment']==='production')>{{ __('arkan_integration.production') }}</option></select></label>
<button class="arkan-btn primary" type="submit" @disabled(!app()->environment('local') && !app(\App\Services\Arkan\ArkanGateService::class)->allowsRealSourceTrials())>{{ __('arkan_integration.discovery_download') }}</button>
</form>
</section>
<section class="arkan-card">
<h2>{{ __('arkan_integration.sync') }}</h2>
<p class="arkan-mini">{{ __('arkan_integration.details') }}</p>
<form method="post" action="{{ route('admin.arkan-integration.sync') }}" class="arkan-fields" data-mutation-lock>
@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<label>{{ __('arkan_integration.select_domain') }}<select name="domain"><option value="customers">{{ __('arkan_integration.customers') }}</option><option value="products">{{ __('arkan_integration.products') }}</option><option value="representatives">{{ __('arkan_integration.rep_people') }}</option><option value="assignments">{{ __('arkan_integration.rep_links') }}</option><option value="categories">{{ __('arkan_integration.domain_names.products') }}</option></select></label>
<label>{{ __('arkan_integration.select_store') }}<select name="store_id" required>@foreach($b2bStores as $store)<option value="{{ $store->id }}">{{ $store->name }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_catalog') }}<select name="catalog_id"><option value="">—</option>@foreach($catalogs as $catalog)<option value="{{ $catalog->id }}">{{ $catalog->name }}</option>@endforeach</select></label>
<label>{{ __('arkan_integration.select_unit') }}<select name="unit_id"><option value="">—</option>@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach</select></label>
<div class="arkan-actions wide">
<button class="arkan-btn primary" name="mode" value="preview" type="submit">{{ __('arkan_integration.run_preview') }}</button>
<button class="arkan-btn" name="mode" value="apply" type="submit">{{ __('arkan_integration.run_apply') }}</button>
</div>
</form>
</section>
@endif

</div>
</main>
</div>
</body>
</html>
