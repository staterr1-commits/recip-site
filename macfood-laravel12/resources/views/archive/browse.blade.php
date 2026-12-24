@extends('layouts.app')
@php
    $v = $filters->values;
    $labels = config('archive_catalog.cultures');
    $page = $recipes->currentPage();
    $with = fn (array $change) => route('archive-recipes.browse', array_filter(array_merge($v, $change), fn ($x) => $x !== null && $x !== ''));
    $activeTheme = isset($v['theme']) ? $themes->firstWhere('slug', $v['theme']) : null;
    $applied = array_filter([
        isset($v['culture']) ? ['label' => $labels[$v['culture']] ?? $v['culture'], 'url' => $with(['culture' => null])] : null,
        isset($v['collection']) ? ['label' => \App\Models\ArchiveRecipe::labelForCollection($v['collection']), 'url' => $with(['collection' => null])] : null,
        $activeTheme ? ['label' => $activeTheme->title, 'url' => $with(['theme' => null])] : null,
        isset($v['q']) ? ['label' => '“'.$v['q'].'”', 'url' => $with(['q' => null])] : null,
    ]);
@endphp
@section('title', 'Browse historical recipes'.($page > 1 ? ' – page '.$page : ''))
@section('description', 'Browse historical recipes from old cookbooks by cuisine, collection and theme on '.config('app.name').'.'.($page > 1 ? ' Page '.$page.'.' : ''))
@section('canonical', route('archive-recipes.browse'))
@if ($filters->isFiltered() || $page > 1 || $recipes->total() === 0)
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Historical recipes', route('archive-recipes.index')], ['Browse']]" />
        <div class="mf-cat-head"><h1 class="mf-h1">Browse historical recipes</h1><span class="mf-muted">Recipes from old cookbooks{{ ($withRecipes = \App\Support\Catalog\CatalogDirectory::cuisinesWithRecipes()) > 1 ? ' of '.$withRecipes.' cuisines' : '' }}</span></div>

        <form method="get" action="{{ route('archive-recipes.browse') }}" class="mf-searchbar" role="search" aria-label="Search historical recipes">
            <label class="sr-only" for="f-q">Search</label>
            <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input id="f-q" type="search" name="q" value="{{ $v['q'] ?? '' }}" maxlength="100" placeholder="Search historical recipes">
            @foreach (['culture', 'collection', 'theme', 'sort'] as $k)@if (isset($v[$k]))<input type="hidden" name="{{ $k }}" value="{{ $v[$k] }}">@endif @endforeach
            <button class="mf-btn">Search</button>
        </form>

        @if ($themes->isNotEmpty())
            <div class="mf-scroll-row" aria-label="Themed collections">
                @foreach ($themes as $t)
                    @php $on = ($v['theme'] ?? null) === $t->slug; @endphp
                    <a class="mf-chip{{ $on ? ' is-on' : '' }}" href="{{ $with(['theme' => $on ? null : $t->slug]) }}" @if ($on) aria-current="true" @endif>{{ $t->title }}@if ($on) <span class="x" aria-hidden="true">✕</span>@endif</a>
                @endforeach
            </div>
        @endif

        <div class="mf-cat">
            <aside class="mf-facets" aria-label="Filters"><h2 class="sr-only">Filters</h2>@include('archive.partials.facets')</aside>
            <div>
                <div class="mf-toolbar">
                    <button class="mf-btn mf-btn-ghost mf-btn-sm mf-filters-btn" type="button" data-toggle="mf-filters" aria-controls="mf-filters" aria-expanded="false">
                        <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg> Filters{{ count($applied) ? ' · '.count($applied) : '' }}
                    </button>
                    <p class="count" style="margin:0"><b>{{ number_format($recipes->total()) }}</b> {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }}</p>
                    <form method="get" action="{{ route('archive-recipes.browse') }}" class="sort">
                        @foreach (['q', 'culture', 'collection', 'theme'] as $k)@if (isset($v[$k]))<input type="hidden" name="{{ $k }}" value="{{ $v[$k] }}">@endif @endforeach
                        <label for="f-sort">Sort</label>
                        <select id="f-sort" name="sort" class="mf-select" data-autosubmit>
                            @foreach (['title' => 'Title A–Z', '-title' => 'Title Z–A'] as $key => $label)
                                <option value="{{ $key }}" @selected(($v['sort'] ?? 'title') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <noscript><button class="mf-btn mf-btn-ghost mf-btn-sm">Sort</button></noscript>
                    </form>
                </div>
                @if ($applied)
                    <div class="mf-applied">
                        @foreach ($applied as $a)<a class="mf-chip is-on" href="{{ $a['url'] }}" aria-label="Remove filter {{ $a['label'] }}">{{ $a['label'] }} <span class="x" aria-hidden="true">✕</span></a>@endforeach
                        <a href="{{ route('archive-recipes.browse') }}">Clear all</a>
                    </div>
                @endif

                @if ($recipes->isEmpty())
                    <div class="mf-empty">
                        @if ($filters->isFiltered())
                            <b>Nothing matches these filters.</b>Try another word or <a href="{{ route('archive-recipes.browse') }}">clear all filters</a>.
                        @else
                            <b>No published historical recipes match these filters yet.</b>Historical recipes appear here once each source has been checked.
                        @endif
                    </div>
                @else
                    <ul class="mf-grid">
                        @foreach ($recipes as $recipe)<li><x-historical-recipe-card :recipe="$recipe" /></li>@endforeach
                    </ul>
                    {{ $recipes->onEachSide(1)->links() }}
                @endif
            </div>
        </div>
    </div>
    <div class="mf-drawer-bg" data-backdrop-for="mf-filters" data-open="false" data-close="mf-filters"></div>
    <div class="mf-drawer" id="mf-filters" data-open="false" role="dialog" aria-modal="true" aria-label="Filters">
        <div class="grab"></div>
        <div class="top"><h2 class="mf-h2" style="margin:0">Filters</h2><button class="mf-btn mf-btn-ghost mf-btn-sm" type="button" data-close="mf-filters">Close</button></div>
        <div class="mf-facets">@include('archive.partials.facets')</div>
    </div>
@endsection
