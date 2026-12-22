{{-- Filter links (work without JavaScript). Counts are of published recipes. --}}
<div class="mf-facet">
    <h3>Cuisine</h3>
    @php $shown = 0; @endphp
    @foreach ($cultures as $c => $n)
        @php $on = ($v['culture'] ?? null) === $c; @endphp
        <a class="opt" href="{{ $with(['culture' => $on ? null : $c]) }}" @if ($on) aria-current="true" @endif><span class="box" aria-hidden="true"></span>{{ $labels[$c] ?? $c }}<small>{{ number_format($n) }}</small></a>
    @endforeach
    @if ($cultures === [])
        <p class="note">Cuisines appear once recipes are published. <a href="{{ route('archive-recipes.cuisines') }}">All cuisines</a></p>
    @endif
</div>
<div class="mf-facet">
    <h3>Collection</h3>
    @forelse ($collections as $c => $n)
        @php $on = ($v['collection'] ?? null) === $c; @endphp
        <a class="opt" href="{{ $with(['collection' => $on ? null : $c]) }}" @if ($on) aria-current="true" @endif><span class="box" aria-hidden="true"></span>{{ \App\Models\ArchiveRecipe::labelForCollection($c) }}<small>{{ number_format($n) }}</small></a>
    @empty
        <p class="note">Collections appear once recipes are published.</p>
    @endforelse
</div>
@if ($themes->isNotEmpty())
    <div class="mf-facet">
        <h3>Theme</h3>
        @foreach ($themes as $t)
            @php $on = ($v['theme'] ?? null) === $t->slug; @endphp
            <a class="opt" href="{{ $with(['theme' => $on ? null : $t->slug]) }}" @if ($on) aria-current="true" @endif><span class="box" aria-hidden="true"></span>{{ $t->title }}</a>
        @endforeach
    </div>
@endif
<div class="mf-facet">
    <h3>Era</h3>
    <p class="note">Available once the years of the books are verified.</p>
</div>
