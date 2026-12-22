@if ($paginator->hasPages())
    <nav aria-label="Pagination">
        <ul class="mf-pager">
            @if ($paginator->onFirstPage())
                <li><span class="off" aria-hidden="true">‹</span></li>
            @else
                <li><a href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="Previous page">‹</a></li>
            @endif
            @foreach ($elements as $element)
                @if (is_string($element))
                    <li><span class="gap" aria-hidden="true">…</span></li>
                @endif
                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <li aria-current="page"><span>{{ $page }}</span></li>
                        @else
                            <li><a href="{{ $url }}" aria-label="Page {{ $page }}">{{ $page }}</a></li>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @if ($paginator->hasMorePages())
                <li><a href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="Next page">›</a></li>
            @else
                <li><span class="off" aria-hidden="true">›</span></li>
            @endif
        </ul>
    </nav>
@endif
