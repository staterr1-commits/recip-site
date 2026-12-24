@extends('layouts.app')

@section('title', $q !== '' ? 'Search: '.$q : 'Search recipes')
@section('robots', 'noindex,follow')
@section('canonical', route('search'))

@php
    $selectClass = 'mf-select';
@endphp

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Search']]" />
        <h1 class="mf-h1">Search recipes</h1>
        <p class="mf-lead">Search modern and historical recipes by dish name or ingredient, for example “chicken” or “lentils”.</p>

        <form action="{{ route('search') }}" method="GET" role="search" style="margin-top:18px">
            <div class="mf-searchbar">
                <label for="q" class="sr-only">Search recipes</label>
                <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input id="q" name="q" type="search" autocomplete="off" data-suggest="{{ route('search.suggest') }}" value="{{ $q }}" maxlength="{{ \App\Support\Search\SearchTerms::MAX_INPUT_LENGTH }}" placeholder="Search by dish or ingredient…">
                <button type="submit" class="mf-btn">Search</button>
            </div>
            <div style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
                <div>
                    <label for="type" class="mf-label">Recipes</label>
                    <select id="type" name="type" class="{{ $selectClass }}">
                        <option value="all" @selected($type === 'all')>All recipes</option>
                        <option value="recipes" @selected($type === 'recipes')>Modern recipes</option>
                        <option value="historical" @selected($type === 'historical')>Historical recipes</option>
                    </select>
                </div>
                <div>
                    <label for="category" class="mf-label">Category</label>
                    <select id="category" name="category" class="{{ $selectClass }}">
                        <option value="">Any category</option>
                        @foreach ($categories as $item)
                            <option value="{{ $item->slug }}" @selected($activeCategory?->is($item))>{{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="cuisine" class="mf-label">Cuisine</label>
                    <select id="cuisine" name="cuisine" class="{{ $selectClass }}">
                        <option value="">Any cuisine</option>
                        @foreach ($cuisines as $item)
                            <option value="{{ $item->slug }}" @selected($activeCuisine?->is($item))>{{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="collection" class="mf-label">Historical collection</label>
                    <select id="collection" name="collection" class="{{ $selectClass }}">
                        <option value="">Any collection</option>
                        @foreach ($collections as $slug => $label)
                            <option value="{{ $slug }}" @selected($activeCollection === $slug)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p class="mf-muted" style="font-size:13px">Category applies to modern recipes only; a historical collection shows historical recipes only.</p>
        </form>

        @if ($result)
            <div class="mf-toolbar" style="margin-top:26px;color:var(--mf-milk2)">
                <p>{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('result', $recipes->total()) }} for “{{ $q }}”</p>
                @if ($recipes->total() > 0)
                    <p>Modern: {{ number_format($result->recipeCount) }} · Historical: {{ number_format($result->historicalCount) }}</p>
                @endif
            </div>
            @if ($result->terms->isEmpty())
                <p class="mf-alert">Please search for a word of at least {{ \App\Support\Search\SearchTerms::MIN_WORD_LENGTH }} letters. Very short words, numbers and words such as “the” or “with” are not searched.</p>
            @elseif ($result->usedPrefix && $recipes->total() > 0)
                <p class="mf-alert">No exact matches, so these results include words that start with what you typed.</p>
            @endif

            <div style="margin-top:16px">
                @if ($recipes->isEmpty() && $recipes->total() > 0)
                    {{-- A page number past the last page (an old or edited link). --}}
                    <div class="mf-empty"><b>This page is past the last page of results.</b><a href="{{ $recipes->url(1) }}">Go to the first page of results</a></div>
                @elseif ($recipes->isEmpty())
                    <div class="mf-empty"><b>No recipes found.</b>Try another word, or fewer filters.</div>
                @else
                    <ul class="mf-grid">
                        @foreach ($recipes as $item)
                            <li>@if ($item instanceof \App\Models\ArchiveRecipe)<x-historical-recipe-card :recipe="$item" />@else<x-recipe-card :recipe="$item" />@endif</li>
                        @endforeach
                    </ul>
                    {{ $recipes->onEachSide(1)->links() }}
                @endif
            </div>
        @endif
    </div>
@endsection
