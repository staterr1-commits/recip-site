@extends('layouts.app')

@section('canonical', $isFiltered ? route('home') : url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))
@section('description', 'Historical recipes from old cookbooks'.($cuisineTotal > 1 ? ' of '.$cuisineTotal.' cuisines' : '').', with the source of every recipe, and simple modern recipes. Search, browse by cuisine or collection.')
@if ($isFiltered)
    @section('robots', 'noindex,follow')
@endif
@unless ($isFiltered || $recipes->currentPage() > 1)
    @push('head')
        <script type="application/ld+json">{!! \App\Support\Seo\StructuredData::encode(\App\Support\Seo\StructuredData::site()) !!}</script>
    @endpush
@endunless

@php
    $chip = fn (bool $on) => 'mf-chip'.($on ? ' is-on' : '');
@endphp

@section('content')
    @unless ($isFiltered)
        <section class="mf-hero">
            <div class="mf-wrap">
                <p class="mf-kicker">Historical recipe archive</p>
                <h1 class="mf-h1">What would you like to cook today?</h1>
                <p class="mf-lead">Recipes from historical cookbooks{{ $cuisineTotal > 1 ? ' of '.$cuisineTotal.' cuisines' : '' }} — transcribed, searchable and ready to read at the stove.</p>
                <form class="mf-bigsearch" action="{{ route('search') }}" method="GET" role="search">
                    <label for="home-q" class="sr-only">Search recipes</label>
                    <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true" style="width:22px;height:22px"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input id="home-q" name="q" type="search" maxlength="100" autocomplete="off" data-suggest="{{ route('search.suggest') }}" placeholder="Dumplings, gingerbread, fish soup…">
                    <button class="mf-btn" type="submit">Search</button>
                </form>
                @if ($popular)
                    <div class="mf-chips mf-quick" aria-label="Popular cuisines">
                        @foreach ($popular as $c)<a class="mf-chip" href="{{ $c->url }}">{{ $c->label }}</a>@endforeach
                        <a class="mf-chip" href="{{ route('archive-recipes.cuisines') }}" style="color:var(--mf-gold2)">All cuisines →</a>
                    </div>
                @endif
                <div class="mf-stats" aria-label="The archive in numbers">
                    @if ($historicalTotal > 0)<div><b>{{ number_format($historicalTotal) }}</b>historical {{ \Illuminate\Support\Str::plural('recipe', $historicalTotal) }}</div>@endif
                    @if ($cuisineTotal > 0)<div><b>{{ $cuisineTotal }}</b>{{ \Illuminate\Support\Str::plural('cuisine', $cuisineTotal) }}</div>@endif
                    @if ($collectionTotal > 0)<div><b>{{ $collectionTotal }}</b>{{ \Illuminate\Support\Str::plural('collection', $collectionTotal) }}</div>@endif
                </div>
            </div>
        </section>

        <div class="mf-wrap">
            @if ($themes->isNotEmpty())
                <section class="mf-sec" aria-labelledby="h-themes">
                    <div class="mf-sec-h"><h2 id="h-themes" class="mf-h2">Themed collections</h2><a href="{{ route('archive-recipes.index') }}">All collections →</a></div>
                    <div @class(['mf-themes', 'is-few' => $themes->count() < 5])>
                        @foreach ($themes as $theme)
                            <a class="mf-theme" href="{{ $theme->url() }}">
                                <span class="mf-tag">Collection</span>
                                <h3>{{ $theme->title }}</h3>
                                @if ($theme->summary)<p>{{ $theme->summary }}</p>@endif
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="mf-sec" aria-labelledby="h-cuisines">
                <div class="mf-sec-h"><h2 id="h-cuisines" class="mf-h2">Cuisines of the world</h2><a href="{{ route('archive-recipes.cuisines') }}">All cuisines →</a></div>
                @include('archive.partials.regions', ['regions' => $regions])
            </section>

            <section class="mf-sec" aria-labelledby="h-latest">
                <div class="mf-sec-h"><h2 id="h-latest" class="mf-h2">From the historical archive</h2>@if ($historical->isNotEmpty())<a href="{{ route('archive-recipes.browse') }}">Browse all →</a>@endif</div>
                @if ($historical->isEmpty())
                    <div class="mf-empty"><b>Historical recipes are being prepared.</b>They will appear here once each source has been checked.</div>
                @else
                    <ul class="mf-grid">@foreach ($historical as $recipe)<li><x-historical-recipe-card :recipe="$recipe" /></li>@endforeach</ul>
                @endif
            </section>
        </div>
    @endunless

    <div class="mf-wrap">
        <section id="modern-recipes" @class(['mf-sec' => ! $isFiltered]) aria-labelledby="recipes-heading">
            @if ($isFiltered)
                <nav class="mf-crumbs" aria-label="Breadcrumb"><a href="{{ route('home') }}">Home</a> / <span aria-current="page">Modern recipes</span></nav>
            @endif
            <div class="mf-sec-h">
                @if ($isFiltered)<h1 id="recipes-heading" class="mf-h2">Matching recipes</h1>@else<h2 id="recipes-heading" class="mf-h2">Modern recipes</h2>@endif
                <p class="mf-muted" style="margin:0">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }}</p>
            </div>
            @include('partials.search-form', [
                'action' => route('home'),
                'id' => 'modern-q',
                'q' => $q,
                'placeholder' => 'Search modern recipes…',
                'keep' => ['category' => $activeCategory?->slug, 'cuisine' => $activeCuisine?->slug],
            ])
            @if ($q !== '')
                <p class="mf-muted" style="font-size:14px;margin-top:-8px">Words shorter than {{ \App\Support\Search\SearchTerms::MIN_WORD_LENGTH }} letters, numbers and common words such as “the”, “and” or “with” are ignored.</p>
            @endif
            <div class="mf-chips" aria-label="Categories" style="margin-bottom:10px">
                <a href="{{ route('home', array_filter(['q' => $q, 'cuisine' => $activeCuisine?->slug])) }}#modern-recipes" class="{{ $chip(! $activeCategory) }}" @if (! $activeCategory) aria-current="true" @endif>All categories</a>
                @foreach ($categories as $category)
                    @php $on = (bool) $activeCategory?->is($category); @endphp
                    <a href="{{ route('home', array_filter(['q' => $q, 'category' => $category->slug, 'cuisine' => $activeCuisine?->slug])) }}#modern-recipes" class="{{ $chip($on) }}" @if ($on) aria-current="true" @endif>{{ $category->name }}</a>
                @endforeach
            </div>
            <div class="mf-chips" aria-label="Cuisines" style="margin-bottom:22px">
                <a href="{{ route('home', array_filter(['q' => $q, 'category' => $activeCategory?->slug])) }}#modern-recipes" class="{{ $chip(! $activeCuisine) }}" @if (! $activeCuisine) aria-current="true" @endif>All cuisines</a>
                @foreach ($cuisines as $cuisine)
                    @php $on = (bool) $activeCuisine?->is($cuisine); @endphp
                    <a href="{{ route('home', array_filter(['q' => $q, 'category' => $activeCategory?->slug, 'cuisine' => $cuisine->slug])) }}#modern-recipes" class="{{ $chip($on) }}" @if ($on) aria-current="true" @endif>{{ $cuisine->name }}</a>
                @endforeach
            </div>
            @include('partials.recipe-grid', ['recipes' => $recipes])
        </section>

        @unless ($isFiltered)
            <section class="mf-trust" aria-label="How we work with sources">
                <div><b>From real cookbooks</b><p>Every historical recipe is a transcription of an old book. The source is shown on each page.</p></div>
                <div><b>Original text kept</b><p>Editors may modernise spelling in a separate edition. The original transcription is never changed.</p></div>
                <div><b>Only confirmed facts</b><p>We show an author or a year only once it is confirmed, and never invent times, servings or images.</p></div>
            </section>
        @endunless
    </div>
@endsection
