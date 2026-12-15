@extends('layouts.app')

@section('title', $q !== '' ? 'Search: '.$q : 'Search recipes')
@section('robots', 'noindex,follow')
@section('canonical', route('search'))

@php
    $selectClass = 'w-full rounded-lg border border-stone-300 bg-white px-3 py-2 text-sm text-stone-800 focus:border-orange-500 focus:outline-none focus:ring-2 focus:ring-orange-200';
@endphp

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <h1 class="text-3xl font-bold text-stone-900">Search recipes</h1>
        <p class="mt-2 text-stone-600">Search modern and historical recipes by dish name or ingredient, for example “chicken” or “lentils”.</p>

        <form action="{{ route('search') }}" method="GET" role="search" class="mt-6 space-y-3">
            <div class="flex w-full max-w-xl gap-2">
                <label for="q" class="sr-only">Search recipes</label>
                <input id="q" name="q" type="search" value="{{ $q }}" maxlength="{{ \App\Support\Search\SearchTerms::MAX_INPUT_LENGTH }}"
                       placeholder="Search by dish or ingredient…"
                       class="flex-1 min-w-0 rounded-lg border border-stone-300 bg-white px-4 py-2.5 text-stone-900 placeholder-stone-400 focus:border-orange-500 focus:outline-none focus:ring-2 focus:ring-orange-200">
                <button type="submit" class="rounded-lg bg-orange-600 px-5 py-2.5 font-semibold text-white hover:bg-orange-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-orange-300">Search</button>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="type" class="block text-xs font-semibold uppercase tracking-wide text-stone-500">Recipes</label>
                    <select id="type" name="type" class="mt-1 {{ $selectClass }}">
                        <option value="all" @selected($type === 'all')>All recipes</option>
                        <option value="recipes" @selected($type === 'recipes')>Modern recipes</option>
                        <option value="historical" @selected($type === 'historical')>Historical recipes</option>
                    </select>
                </div>
                <div>
                    <label for="category" class="block text-xs font-semibold uppercase tracking-wide text-stone-500">Category</label>
                    <select id="category" name="category" class="mt-1 {{ $selectClass }}">
                        <option value="">Any category</option>
                        @foreach ($categories as $item)
                            <option value="{{ $item->slug }}" @selected($activeCategory?->is($item))>{{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="cuisine" class="block text-xs font-semibold uppercase tracking-wide text-stone-500">Cuisine</label>
                    <select id="cuisine" name="cuisine" class="mt-1 {{ $selectClass }}">
                        <option value="">Any cuisine</option>
                        @foreach ($cuisines as $item)
                            <option value="{{ $item->slug }}" @selected($activeCuisine?->is($item))>{{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="collection" class="block text-xs font-semibold uppercase tracking-wide text-stone-500">Historical collection</label>
                    <select id="collection" name="collection" class="mt-1 {{ $selectClass }}">
                        <option value="">Any collection</option>
                        @foreach ($collections as $slug => $label)
                            <option value="{{ $slug }}" @selected($activeCollection === $slug)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p class="text-xs text-stone-500">Category applies to modern recipes only; a historical collection shows historical recipes only.</p>
        </form>

        @if ($result)
            <div class="mt-8 flex flex-wrap items-baseline gap-x-4 gap-y-1 text-sm text-stone-500">
                <p>{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('result', $recipes->total()) }} for “{{ $q }}”</p>
                @if ($recipes->total() > 0)
                    <p>Modern: {{ number_format($result->recipeCount) }} · Historical: {{ number_format($result->historicalCount) }}</p>
                @endif
            </div>
            @if ($result->terms->isEmpty())
                <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Please search for a word of at least {{ \App\Support\Search\SearchTerms::MIN_WORD_LENGTH }} letters. Very short words, numbers and words such as “the” or “with” are not searched.</p>
            @elseif ($result->usedPrefix)
                <p class="mt-3 rounded-lg border border-stone-200 bg-white p-4 text-sm text-stone-600">No exact matches, so these results include words that start with what you typed.</p>
            @endif

            <div class="mt-4">
                @if ($recipes->isEmpty())
                    <p class="rounded-lg border border-dashed border-stone-300 bg-white p-8 text-center text-stone-500">No recipes found.</p>
                @else
                    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        @foreach ($recipes as $item)
                            @if ($item instanceof \App\Models\ArchiveRecipe)
                                <x-historical-recipe-card :recipe="$item" />
                            @else
                                <x-recipe-card :recipe="$item" />
                            @endif
                        @endforeach
                    </div>
                    <div class="mt-10">
                        {{ $recipes->onEachSide(1)->links() }}
                    </div>
                @endif
            </div>
        @endif
    </div>
@endsection
