<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('arkan_integration.title') }} · FOODEX</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
<style>
body{margin:0;background:var(--foodex-background);color:var(--foodex-ink)}
.arkan-workspace{max-width:1060px;display:grid;gap:16px;margin:0 auto}
.arkan-card{background:#fff;border:1px solid var(--foodex-border);border-radius:16px;padding:20px;box-shadow:var(--foodex-shadow-sm);min-width:0}
.arkan-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.arkan-fields label{display:grid;gap:6px;font-weight:700}
.arkan-fields input,.arkan-fields select{width:100%;min-height:44px;min-width:0;padding:8px 10px;border:1px solid var(--foodex-border);border-radius:9px;font:inherit;box-sizing:border-box}
.arkan-fields .wide{grid-column:1/-1}
.arkan-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.arkan-actions button,.arkan-actions select{min-height:44px}
.arkan-actions label{display:grid;gap:6px}
.arkan-notice{padding:12px;background:var(--foodex-green-soft);border-radius:10px}
.arkan-summary{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.arkan-summary>div{border:1px solid var(--foodex-border);border-radius:10px;padding:12px}
.arkan-table-wrap{overflow:auto;max-width:100%}
.arkan-table{width:100%;border-collapse:collapse}
.arkan-table th,.arkan-table td{padding:10px;border-bottom:1px solid var(--foodex-border);text-align:start;vertical-align:top}
.arkan-workspace h2{margin-top:0}
.arkan-tabs{display:flex;gap:8px;overflow-x:auto;scrollbar-width:thin;padding:4px 0}
.arkan-tab{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:9px 16px;border:1px solid var(--foodex-border);border-radius:10px;text-decoration:none;white-space:nowrap;color:var(--foodex-ink);font-weight:700}
.arkan-tab[aria-current="page"]{background:var(--foodex-green);border-color:var(--foodex-green);color:#fff}
.arkan-mini{color:var(--foodex-muted);font-size:.875rem}
.arkan-report-controls{display:flex;gap:10px;align-items:end;flex-wrap:wrap}
.arkan-report-controls label{display:grid;gap:5px;flex:1 1 142px;min-width:130px}
.arkan-report-controls select,.arkan-report-controls input{width:100%;min-height:44px;padding:8px;border:1px solid var(--foodex-border);border-radius:9px;font:inherit}
.arkan-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.arkan-kpis div{border:1px solid var(--foodex-border);border-radius:12px;padding:12px}
.arkan-kpis strong{display:block;font-size:1.35rem}
.arkan-pager{display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding-top:12px}
.arkan-pager a{color:var(--foodex-green);font-weight:700}
.arkan-table a{color:var(--foodex-green);font-weight:700}
@media(max-width:767px){.arkan-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.arkan-report-controls{gap:8px}.arkan-report-controls label{min-width:100%}.arkan-table-wrap{overflow-x:auto}}
@media(max-width:767px){.arkan-fields,.arkan-summary{grid-template-columns:1fr}.arkan-card{padding:16px}}
</style>
</head>
<body>
<div class="foodex-admin-layout" data-arkan-integration="p0">
<aside class="sidebar">@include('admin._sidebar',['navGroups'=>$navGroups,'navContext'=>$navContext,'user'=>$user])</aside>
<main class="foodex-admin-main foodex-admin-page foodex-settings-surface">
@include('admin._global-header')
@include('admin._admin-center-switcher',['active'=>'settings'])
<div class="arkan-workspace"><a class="arkan-tab" href="{{ route('admin.arkan-integration.customer-ledger') }}">{{ __('arkan_operational.customers') }}</a><div class="foodex-page-toolbar"><div><a href="{{ route('admin.arkan-integration.index') }}">{{ __('arkan_operational.settings') }}</a><h1>{{ __('arkan_operational.preview_title') }}</h1></div></div>
<a class="arkan-tab" href="{{ route('admin.arkan-integration.reconciliation',['environment'=>$environment]) }}">{{ __('arkan_operational.report') }}</a><nav class="arkan-tabs">@foreach(['connection','schedules','reports','discovery'] as $tab)<a class="arkan-tab" href="{{ route('admin.arkan-integration.index',['tab'=>$tab]) }}">{{ __('arkan_integration.tab_'.$tab) === 'arkan_integration.tab_'.$tab ? ucfirst($tab) : __('arkan_integration.tab_'.$tab) }}</a>@endforeach<a class="arkan-tab" aria-current="page" href="{{ route('admin.arkan-integration.preview') }}">{{ __('arkan_operational.preview') }}</a></nav>
<nav class="arkan-tabs">@foreach(['progress'=>(__('arkan_operational.progress')),'records'=>(__('arkan_operational.records'))] as $k=>$label)<a class="arkan-tab" @if($panel===$k) aria-current="page" @endif href="{{ route('admin.arkan-integration.preview',['panel'=>$k,'environment'=>$environment,'table'=>$table]) }}">{{ $label }}</a>@endforeach</nav>
<div class="arkan-notice">{{ __('arkan_operational.staging_notice') }}</div>
@if(session('preview_status'))<div class="foodex-state">{{ session('preview_status') }}</div>@endif
<section class="arkan-card"><form class="arkan-report-controls" method="get"><input type="hidden" name="panel" value="{{ $panel }}"><label>{{ __('arkan_operational.environment') }}<select name="environment">@foreach(['production','local'] as $e)<option @selected($environment===$e)>{{ $e }}</option>@endforeach</select></label><label>{{ __('arkan_operational.table') }}<select name="table">@foreach($tables as $t)<option @selected($table===$t)>{{ $t }}</option>@endforeach</select></label><button class="foodex-primary">{{ __('arkan_operational.view') }}</button></form><form class="arkan-actions" method="post" action="{{ route('admin.arkan-integration.preview.run') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><input type="hidden" name="table" value="{{ $table }}"><button class="foodex-primary">{{ __('arkan_operational.next_batch') }}</button><button class="foodex-primary" name="refresh_counts" value="1">{{ __('arkan_operational.refresh_counts') }}</button></form></section>
<section class="arkan-card"><h2>{{ __('arkan_operational.customer_sync') }}</h2><form method="post" action="{{ route('admin.arkan-integration.preview.run') }}">@csrf<input type="hidden" name="environment" value="{{ $environment }}"><input type="hidden" name="table" value="{{ $table }}"><input type="hidden" name="save_export_setting" value="1"><label><input type="checkbox" name="customer_export" value="1" @checked((bool) \Illuminate\Support\Facades\DB::table('arkan_convergence_settings')->where('environment',$environment)->value('customer_export'))> {{ __('arkan_operational.customer_export') }}</label> <button class="foodex-primary">{{ __('arkan_operational.save') }}</button></form><p>{{ __('arkan_operational.writer_blocked') }}</p><p>{{ __('arkan_operational.blocked_outbox') }}: {{ \Illuminate\Support\Facades\DB::table('arkan_customer_outbox')->count() }}</p></section>@if($panel==='progress')
<section class="arkan-card" id="arkan-progress"><div class="arkan-kpis"><div><span>{{ __('arkan_operational.table_completion') }}</span><strong>{{ $overall }}%</strong></div><div><span>{{ __('arkan_operational.target_tables') }}</span><strong>{{ count($tables) }}</strong></div><div><span>{{ __('arkan_operational.staged_rows') }}</span><strong>{{ number_format(array_sum(array_column($progress,'count'))) }}</strong></div><div><span>{{ __('arkan_operational.reconciliation') }}</span><strong>{{ __('arkan_operational.pending') }}</strong></div></div><div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="arkan-progress"><thead><tr><th>{{ __('arkan_operational.table') }}</th><th>{{ __('arkan_operational.staged_source') }}</th><th>{{ __('arkan_operational.percent') }}</th></tr></thead><tbody>@foreach($progress as $name=>$p)<tr><td><a href="{{ route('admin.arkan-integration.preview',['panel'=>'records','environment'=>$environment,'table'=>$name]) }}">{{ $name }}</a></td><td>{{ number_format($p['count']) }} / {{ $p['total']===null?'?':number_format($p['total']) }}</td><td>@if($p['percent']!==null)<progress style="accent-color:var(--foodex-green);width:65%" max="100" value="{{ $p['percent'] }}"></progress> {{ $p['percent'] }}%@else — @endif</td></tr>@endforeach</tbody></table></div></section>
@else
<section class="arkan-card"><h2>{{ $table }} — {{ number_format($rows->total()) }}</h2><div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="server-paginated-arkan-preview"><thead><tr><th>{{ __('arkan_operational.source_id') }}</th><th>{{ __('arkan_operational.data') }}</th><th>{{ __('arkan_operational.observed') }}</th></tr></thead><tbody>@foreach($rows as $row)<tr><td>{{ $row->id }}</td><td><details><summary>{{ __('arkan_operational.view_record') }}</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode(json_decode($row->payload,true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details></td><td>{{ $row->observed_at }}</td></tr>@endforeach</tbody></table></div><div class="arkan-pager">@if(!$rows->onFirstPage())<a href="{{ $rows->url(1) }}">«</a><a href="{{ $rows->previousPageUrl() }}">{{ __('arkan_operational.previous') }}</a>@endif @for($i=max(1,$rows->currentPage()-2);$i<=min($rows->lastPage(),$rows->currentPage()+2);$i++)<a class="arkan-tab" @if($i===$rows->currentPage()) aria-current="page" @endif href="{{ $rows->url($i) }}">{{ $i }}</a>@endfor @if($rows->hasMorePages())<a href="{{ $rows->nextPageUrl() }}">{{ __('arkan_operational.next') }}</a><a href="{{ $rows->url($rows->lastPage()) }}">»</a>@endif <span>{{ $rows->firstItem() ?? 0 }}–{{ $rows->lastItem() ?? 0 }} / {{ $rows->total() }}</span></div></section>
@endif
</div></main></div><script>let busy=false;setInterval(async()=>{if(busy||document.hidden||!document.getElementById('arkan-progress'))return;busy=true;try{const r=await fetch(location.href,{cache:'no-store'});if(r.ok){const n=new DOMParser().parseFromString(await r.text(),'text/html').getElementById('arkan-progress');if(n)document.getElementById('arkan-progress').replaceWith(n)}}catch(e){}finally{busy=false}},5000)</script></body></html>