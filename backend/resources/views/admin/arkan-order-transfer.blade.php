@include('admin._arkan-transfer-head', ['titleKey' => 'arkan_transfer.orders_title', 'subtitleKey' => 'arkan_transfer.orders_subtitle'])
<section class="at-kpis foodex-admin-page" data-pagination-required="true">
@foreach(['pending','ready','blocked','transferred','failed'] as $k)
<div class="at-kpi"><small>{{ __('arkan_transfer.kpi_'.$k) }}</small><strong>{{ $kpis[$k] ?? 0 }}</strong></div>
@endforeach
</section>
<section class="at-card foodex-admin-page" data-pagination-required="true">
<form method="get" class="at-actions" style="margin-bottom:12px">
<input class="at-input" type="search" name="q" value="{{ $search }}" placeholder="{{ __('arkan_transfer.search_placeholder') }}" aria-label="{{ __('arkan_transfer.search') }}">
<select class="at-input" name="status" aria-label="{{ __('arkan_transfer.filter_status') }}">
<option value="all" @selected($bucket === 'all')>{{ __('arkan_transfer.filter_all') }}</option>
@foreach(['pending','ready','blocked','transferred','failed'] as $k)
<option value="{{ $k }}" @selected($bucket === $k)>{{ __('arkan_transfer.status_'.$k) }}</option>
@endforeach
</select>
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.apply') }}</button>
<span class="at-muted">{{ __('arkan_transfer.writer_not_approved') }}</span>
</form>
<div class="at-table-wrap"><table class="at-table">
<thead><tr>
<th>{{ __('arkan_transfer.col_order') }}</th><th>{{ __('arkan_transfer.col_customer') }}</th>
<th>{{ __('arkan_transfer.col_date') }}</th><th>{{ __('arkan_transfer.col_warehouse') }}</th>
<th>{{ __('arkan_transfer.col_driver_van') }}</th><th>{{ __('arkan_transfer.col_quantity') }}</th>
<th>{{ __('arkan_transfer.col_total') }}</th><th>{{ __('arkan_transfer.col_payment') }}</th>
<th>{{ __('arkan_transfer.col_eligibility') }}</th><th>{{ __('arkan_transfer.col_blocking_reason') }}</th>
<th>{{ __('arkan_transfer.col_document') }}</th><th>{{ __('arkan_transfer.col_attempts') }}</th>
<th>{{ __('arkan_transfer.col_actions') }}</th>
</tr></thead>
<tbody>
@forelse($rows as $row)
<tr>
<td><strong>{{ $row['order_number'] }}</strong><br><span class="at-muted">#{{ $row['outbox_id'] }} · {{ $row['order_status'] ?? '' }}</span></td>
<td>{{ $row['customer_name'] ?? '—' }}@if($row['arkan_customer_id'])<br><span class="at-muted">{{ __('arkan_transfer.col_arkan_id') }}: {{ $row['arkan_customer_id'] }}</span>@endif</td>
<td>{{ $row['date'] ?? '—' }}</td>
<td>{{ $row['warehouse'] ?? '—' }}</td>
<td>{{ $row['driver'] ?? '—' }}@if($row['van'])<br><span class="at-muted">{{ $row['van'] }}</span>@endif</td>
<td>{{ $row['quantity'] ?? '—' }}</td>
<td>{{ $row['total'] ?? '—' }} {{ $row['currency'] ?? '' }}</td>
<td>{{ $row['payment_status'] ?? '—' }}</td>
<td><span class="at-badge">{{ __('arkan_transfer.status_'.$row['bucket']) }}</span><br><span class="at-muted">{{ $row['status'] }}</span></td>
<td>@forelse($row['reasons'] as $reason)<div>{{ __('arkan_transfer.reason_'.$reason) }}</div>@empty—@endforelse</td>
<td>{{ $row['document_reference'] ?? '—' }}@if($row['transferred_at'])<br><span class="at-muted">{{ $row['transferred_at'] }}</span>@endif</td>
<td>{{ $row['attempts'] }}<br><span class="at-muted">{{ __('arkan_transfer.updated_at') }}: {{ $row['updated_at'] ?? '—' }}</span></td>
<td>
@if($row['bucket'] !== 'transferred')
<form method="post" class="at-inline-form" action="{{ route('admin.arkan-transfer.orders.record-document', ['outbox' => $row['outbox_id']]) }}">
@csrf
<label class="at-muted">{{ __('arkan_transfer.record_document') }}
<input class="at-input" name="document_reference" required maxlength="120" placeholder="{{ __('arkan_transfer.document_reference') }}">
</label>
<label class="at-muted"><input type="checkbox" name="confirm" value="1" required> {{ __('arkan_transfer.confirm_verified') }}</label>
<button class="at-btn primary" type="submit">{{ __('arkan_transfer.record') }}</button>
</form>
@else<span class="at-muted">{{ __('arkan_transfer.status_transferred') }}</span>@endif
</td>
</tr>
@empty<tr><td colspan="13">{{ __('arkan_transfer.no_records') }}</td></tr>@endforelse
</tbody></table></div>
</section>
@include('admin._arkan-transfer-foot')
