@if ($paginator->hasPages())
    <nav aria-label="Pagination">
        <ul class="mf-pager">
            @if ($paginator->onFirstPage())
                <li><span class="off" aria-hidden="true">‹</span></li>
            @else
                <li><a href="{{ $paginator->currentPage() === 2 ? \App\Support\Seo\PageOneUrl::strip($paginator->previousPageUrl()) : $paginator->previousPageUrl() }}" rel="prev" aria-label="Previous page">‹</a></li>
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
                            <li><a href="{{ $page === 1 ? \App\Support\Seo\PageOneUrl::strip($url) : $url }}" aria-label="Page {{ $page }}">{{ $page }}</a></li>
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
        @php $jumps = \App\Support\Seo\PageJumps::for($paginator->currentPage(), $paginator->lastPage()); @endphp
        @if ($jumps !== [])
            <p class="mf-jumps"><span>Jump to page</span>
                @foreach ($jumps as $jump)
                    <a href="{{ $paginator->url($jump) }}" aria-label="Page {{ $jump }}">{{ $jump }}</a>
                @endforeach
            </p>
        @endif
    </nav>
@endif
