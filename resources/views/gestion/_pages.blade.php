@if ($pages->lastPage() > 1)
<div class="pager">
  @for ($p = 1; $p <= $pages->lastPage(); $p++)
    @if ($p === $pages->currentPage())<span class="on">{{ $p }}</span>@else<a href="{{ $pages->url($p) }}">{{ $p }}</a>@endif
  @endfor
</div>
@endif
