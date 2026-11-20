<div class="pagination" aria-label="الصفحات">
<span>صفحة {{ $page->currentPage() }} من {{ $page->lastPage() }}</span><div class="actions">
@if($page->previousPageUrl())<a class="button secondary small" href="{{ $page->previousPageUrl() }}">السابق</a>@endif
@if($page->nextPageUrl())<a class="button secondary small" href="{{ $page->nextPageUrl() }}">التالي</a>@endif
</div></div>
