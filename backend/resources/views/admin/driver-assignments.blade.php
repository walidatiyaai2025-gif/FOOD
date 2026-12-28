@include('admin._arkan-transfer-head', ['titleKey' => 'arkan_transfer.driver_assignments_title', 'subtitleKey' => 'arkan_transfer.driver_assignments_subtitle'])
<section class="at-kpis foodex-admin-page" data-pagination-required="true">
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_drivers') }}</small><strong>{{ $kpis['drivers'] ?? 0 }}</strong></div>
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_assigned_customers') }}</small><strong>{{ $kpis['assigned'] ?? 0 }}</strong></div>
</section>
@if($counts->isNotEmpty())
<section class="at-card foodex-admin-page" data-pagination-required="true">
<div class="at-table-wrap"><table class="at-table">
<thead><tr><th>{{ __('arkan_transfer.col_driver') }}</th><th>{{ __('arkan_transfer.col_code') }}</th><th>{{ __('arkan_transfer.col_assigned_customers') }}</th></tr></thead>
<tbody>
@foreach($counts as $count)
<tr><td>{{ $count['name'] ?? '—' }}</td><td>{{ $count['code'] ?? '—' }}</td><td><strong>{{ $count['count'] }}</strong></td></tr>
@endforeach
</tbody></table></div>
</section>
@endif
<section class="at-card">
<form method="get" class="at-actions" style="margin-bottom:12px">
<input class="at-input" type="search" name="q" value="{{ $search }}" placeholder="{{ __('arkan_transfer.search_placeholder') }}" aria-label="{{ __('arkan_transfer.search') }}">
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.apply') }}</button>
</form>
<div class="at-table-wrap"><table class="at-table">
<thead><tr>
<th>{{ __('arkan_transfer.col_driver') }}</th><th>{{ __('arkan_transfer.col_customer') }}</th>
<th>{{ __('arkan_transfer.col_phone') }}</th><th>{{ __('arkan_transfer.col_arkan_id') }}</th>
<th>{{ __('arkan_transfer.col_sequence') }}</th><th>{{ __('arkan_transfer.col_observed_at') }}</th>
</tr></thead>
<tbody>
@forelse($rows as $row)
<tr>
<td><strong>{{ $row['representative_name'] ?? '—' }}</strong><br><span class="at-muted">{{ $row['representative_code'] ?? '' }} {{ $row['representative_arkan_id'] ?? '' }}@if($row['representative_active'] !== null) · {{ __('arkan_transfer.status_'.($row['representative_active'] ? 'active' : 'inactive')) }}@endif</span></td>
<td>{{ $row['customer_name'] ?? '—' }}<br><span class="at-muted">#{{ $row['customer_id'] }}</span></td>
<td>{{ $row['customer_phone'] ?? '—' }}</td>
<td>{{ $row['arkan_customer_id'] ?? '—' }}</td>
<td>{{ $row['sequence'] ?? '—' }}</td>
<td>{{ $row['observed_at'] ?? '—' }}</td>
</tr>
@empty<tr><td colspan="6">{{ __('arkan_transfer.no_records') }}</td></tr>@endforelse
</tbody></table></div>
</section>
@include('admin._arkan-transfer-foot')
