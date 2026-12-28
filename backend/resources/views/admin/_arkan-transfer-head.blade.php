<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>FOODEX | {{ __($titleKey) }}</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
<style>
.at-shell{display:grid;gap:14px}
.at-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px}
.at-kpi{background:#fff;border:1px solid var(--foodex-border);border-radius:10px;padding:12px}
.at-kpi small{display:block;color:var(--foodex-muted);font-size:11px;margin-bottom:4px}
.at-kpi strong{font-size:18px;color:var(--foodex-ink)}
.at-tabs{display:flex;flex-wrap:wrap;gap:6px;border-bottom:1px solid var(--foodex-border);padding-bottom:8px}
.at-tab{padding:7px 11px;border-radius:8px;border:1px solid var(--foodex-border);background:#fff;color:var(--foodex-ink);text-decoration:none;font-size:12px;font-weight:600}
.at-tab.active{background:var(--foodex-green);color:#fff;border-color:var(--foodex-green)}
.at-card{background:#fff;border:1px solid var(--foodex-border);border-radius:10px;padding:16px}
.at-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.at-btn{padding:8px 13px;border-radius:8px;border:1px solid var(--foodex-border);background:#fff;color:var(--foodex-ink);font-weight:600;cursor:pointer;text-decoration:none;font-size:13px}
.at-btn.primary{background:var(--foodex-green);color:#fff;border-color:var(--foodex-green)}
.at-btn[disabled]{opacity:.55;cursor:not-allowed}
.at-table-wrap{overflow-x:auto}
.at-table{width:100%;border-collapse:collapse;font-size:12px}
.at-table th,.at-table td{border-bottom:1px solid var(--foodex-border);padding:8px;text-align:start;vertical-align:top}
.at-input{padding:7px 9px;border:1px solid var(--foodex-border);border-radius:8px;font-size:13px}
.at-badge{display:inline-block;padding:2px 8px;border-radius:999px;border:1px solid var(--foodex-border);font-size:11px;font-weight:700}
.at-muted{color:var(--foodex-muted);font-size:12px}
.at-warn{color:var(--foodex-palette-c2410c);font-weight:700}
.at-inline-form{display:grid;gap:6px;min-width:190px}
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
<h1>{{ __($titleKey) }}</h1>
<small>{{ __($subtitleKey) }}</small>
</div>
<div class="at-actions">
<button class="at-btn" type="button" disabled title="{{ __('arkan_transfer.writer_not_approved') }}">{{ __('arkan_transfer.transfer_disabled') }}</button>
<a class="at-btn" href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}">{{ __('arkan_transfer.export_csv') }}</a>
</div>
</div>
@if(session('arkan_status'))<div class="at-card" style="border-color:var(--foodex-green);margin-bottom:12px">{{ session('arkan_status') }}</div>@endif
@if($errors->any())<div class="at-card at-warn" style="margin-bottom:12px">{{ $errors->first() }}</div>@endif
@if(!empty($schemaMissing))<div class="at-card at-warn" style="margin-bottom:12px">{{ __('arkan_transfer.schema_missing') }}</div>@endif
<div class="at-shell">
<nav class="at-tabs">
<a class="at-tab {{ $activeTransferTab === 'orders' ? 'active' : '' }}" href="{{ route('admin.arkan-transfer.orders') }}">{{ __('arkan_transfer.nav_orders') }}</a>
<a class="at-tab {{ $activeTransferTab === 'customers' ? 'active' : '' }}" href="{{ route('admin.arkan-transfer.customers') }}">{{ __('arkan_transfer.nav_customers') }}</a>
<a class="at-tab {{ $activeTransferTab === 'duplicate-phones' ? 'active' : '' }}" href="{{ route('admin.arkan-transfer.duplicate-phones') }}">{{ __('arkan_transfer.nav_duplicate_phones') }}</a>
<a class="at-tab {{ $activeTransferTab === 'driver-assignments' ? 'active' : '' }}" href="{{ route('admin.arkan-transfer.driver-assignments') }}">{{ __('arkan_transfer.nav_driver_assignments') }}</a>
</nav>
