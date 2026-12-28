@include('admin._arkan-transfer-head', ['titleKey' => 'arkan_transfer.duplicate_phones_title', 'subtitleKey' => 'arkan_transfer.duplicate_phones_subtitle'])
<section class="at-kpis foodex-admin-page" data-pagination-required="true">
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_duplicate_groups') }}</small><strong>{{ $kpis['groups'] ?? 0 }}</strong></div>
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_records') }}</small><strong>{{ $kpis['records'] ?? 0 }}</strong></div>
</section>
<section class="at-card foodex-admin-page" data-pagination-required="true">
<form method="get" class="at-actions" style="margin-bottom:12px">
<input class="at-input" type="search" name="q" value="{{ $search }}" placeholder="{{ __('arkan_transfer.search_placeholder') }}" aria-label="{{ __('arkan_transfer.search') }}">
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.apply') }}</button>
</form>
<div class="at-table-wrap"><table class="at-table">
<thead><tr>
<th>{{ __('arkan_transfer.col_phone') }}</th><th>{{ __('arkan_transfer.col_source') }}</th>
<th>{{ __('arkan_transfer.col_name') }}</th><th>{{ __('arkan_transfer.col_arkan_id') }}</th>
<th>{{ __('arkan_transfer.filter_status') }}</th>
</tr></thead>
<tbody>
@forelse($rows as $group)
@foreach($group['records'] as $i => $record)
<tr>
@if($i === 0)<td rowspan="{{ count($group['records']) }}"><strong>{{ $group['phone'] }}</strong><br><span class="at-muted">{{ count($group['records']) }}</span></td>@endif
<td>{{ $record['source'] }} #{{ $record['id'] }}<br><span class="at-muted">{{ $record['phone'] }}</span></td>
<td>{{ $record['name'] ?? '—' }}</td>
<td>{{ $record['arkan_id'] ?? '—' }}</td>
<td>{{ $record['status'] ? __('arkan_transfer.status_'.$record['status']) : __('arkan_transfer.status_unknown') }}</td>
</tr>
@endforeach
@empty<tr><td colspan="5">{{ __('arkan_transfer.no_records') }}</td></tr>@endforelse
</tbody></table></div>
</section>
@include('admin._arkan-transfer-foot')
