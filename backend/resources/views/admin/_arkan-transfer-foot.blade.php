@if(isset($rows) && method_exists($rows, 'lastPage') && $rows->lastPage() > 1)
<div class="at-actions" style="justify-content:space-between">
<span class="at-muted">{{ __('arkan_transfer.page_of', ['page' => $rows->currentPage(), 'last' => $rows->lastPage(), 'total' => $rows->total()]) }}</span>
<span class="at-actions">
@if($rows->previousPageUrl())<a class="at-btn" href="{{ $rows->previousPageUrl() }}">{{ __('arkan_transfer.previous') }}</a>@endif
@if($rows->nextPageUrl())<a class="at-btn" href="{{ $rows->nextPageUrl() }}">{{ __('arkan_transfer.next') }}</a>@endif
</span>
</div>
@endif
</div>
</main>
</div>
</body>
</html>
