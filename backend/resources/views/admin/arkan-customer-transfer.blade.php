@include('admin._arkan-transfer-head', ['titleKey' => 'arkan_transfer.customers_title', 'subtitleKey' => 'arkan_transfer.customers_subtitle'])
<section class="at-kpis foodex-admin-page" data-pagination-required="true">
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_unlinked') }}</small><strong>{{ $kpis['unlinked'] ?? 0 }}</strong></div>
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_linked') }}</small><strong>{{ $kpis['linked'] ?? 0 }}</strong></div>
</section>
<section class="at-card foodex-admin-page" data-pagination-required="true">
<form method="get" class="at-actions" style="margin-bottom:12px">
<input class="at-input" type="search" name="q" value="{{ $search }}" placeholder="{{ __('arkan_transfer.search_placeholder') }}" aria-label="{{ __('arkan_transfer.search') }}">
<select class="at-input" name="linkage" aria-label="{{ __('arkan_transfer.filter_linkage') }}">
<option value="unlinked" @selected($linkage === 'unlinked')>{{ __('arkan_transfer.status_unlinked') }}</option>
<option value="linked" @selected($linkage === 'linked')>{{ __('arkan_transfer.status_linked') }}</option>
<option value="all" @selected($linkage === 'all')>{{ __('arkan_transfer.filter_all') }}</option>
</select>
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.apply') }}</button>
<span class="at-muted">{{ __('arkan_transfer.writer_not_approved') }}</span>
</form>
<div class="at-table-wrap"><table class="at-table">
<thead><tr>
<th>{{ __('arkan_transfer.col_name') }}</th><th>{{ __('arkan_transfer.col_phone') }}</th>
<th>{{ __('arkan_transfer.col_email') }}</th><th>{{ __('arkan_transfer.col_address') }}</th>
<th>{{ __('arkan_transfer.col_date') }}</th><th>{{ __('arkan_transfer.col_approval') }}</th>
<th>{{ __('arkan_transfer.col_linkage') }}</th><th>{{ __('arkan_transfer.col_eligibility') }}</th>
<th>{{ __('arkan_transfer.col_blocking_reason') }}</th><th>{{ __('arkan_transfer.col_actions') }}</th>
</tr></thead>
<tbody>
@forelse($rows as $row)
<tr>
<td><strong>{{ $row['name'] ?? '—' }}</strong><br><span class="at-muted">#{{ $row['id'] }}</span></td>
<td>{{ $row['phone'] ?? '—' }}@if($row['duplicate_phone'])<br><span class="at-warn">{{ __('arkan_transfer.duplicate_phone_warning') }}</span>@endif</td>
<td>{{ $row['email'] ?? '—' }}</td>
<td>{{ $row['address'] ?? '—' }}</td>
<td>{{ $row['created_at'] ?? '—' }}</td>
<td>{{ $row['approval_status'] ?? __('arkan_transfer.status_unknown') }}</td>
<td>@if($row['linked'])<span class="at-badge">{{ __('arkan_transfer.status_linked') }}</span><br><span class="at-muted">{{ $row['arkan_id'] }}</span>@else<span class="at-badge">{{ __('arkan_transfer.status_unlinked') }}</span>@endif</td>
<td>{{ $row['bucket'] === 'linked' ? __('arkan_transfer.status_linked') : __('arkan_transfer.status_'.$row['bucket']) }}</td>
<td>@forelse($row['reasons'] as $reason)<div>{{ __('arkan_transfer.reason_'.$reason) }}</div>@empty—@endforelse</td>
<td>
@if(! $row['linked'])
<form method="post" class="at-inline-form" action="{{ route('admin.arkan-transfer.customers.link', ['customer' => $row['id']]) }}">
@csrf
<label class="at-muted">{{ __('arkan_transfer.link_customer') }}
<input class="at-input" name="arkan_customer_id" required maxlength="190" placeholder="{{ __('arkan_transfer.arkan_customer_id') }}">
</label>
<label class="at-muted"><input type="checkbox" name="confirm" value="1" required> {{ __('arkan_transfer.confirm_linkage') }}</label>
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.link') }}</button>
</form>
@else<span class="at-muted">{{ __('arkan_transfer.status_linked') }}</span>@endif
</td>
</tr>
@empty<tr><td colspan="10">{{ __('arkan_transfer.no_records') }}</td></tr>@endforelse
</tbody></table></div>
</section>
@include('admin._arkan-transfer-foot')
