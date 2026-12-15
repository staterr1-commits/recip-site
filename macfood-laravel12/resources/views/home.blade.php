@extends('layouts.app')

@section('canonical', $isFiltered ? route('home') : url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))
@if ($isFiltered)
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <section class="bg-gradient-to-b from-orange-50 to-stone-50 border-b border-stone-200">
        <div class="max-w-6xl mx-auto px-4 py-12">
            <h1 class="text-3xl md:text-4xl font-bold text-stone-900">Simple recipes from around the world</h1>
            <p class="mt-3 max-w-2xl text-stone-600">Clear ingredient lists and step-by-step instructions. Pick a category or cuisine, or search for a dish or ingredient.</p>
            <div class="mt-6">
                @include('partials.search-form', [
                    'action' => route('home'),
                    'q' => $q,
                    'keep' => ['category' => $activeCategory?->slug, 'cuisine' => $activeCuisine?->slug],
                ])
            </div>
            @if ($q !== '')
                <p class="mt-2 text-sm text-stone-500">Words shorter than {{ \App\Support\Search\SearchTerms::MIN_WORD_LENGTH }} letters, numbers and common words such as “the”, “and” or “with” are ignored.</p>
            @endif
        </div>
    </section>

    <div class="max-w-6xl mx-auto px-4 py-8">
        <section aria-labelledby="filter-categories">
            <h2 id="filter-categories" class="text-sm font-semibold uppercase tracking-wide text-stone-500">Categories</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                <a href="{{ route('home', array_filter(['q' => $q, 'cuisine' => $activeCuisine?->slug])) }}"
                   @class(['rounded-full border px-3 py-1 text-sm', 'border-orange-600 bg-orange-600 text-white' => ! $activeCategory, 'border-stone-300 bg-white hover:border-orange-400' => $activeCategory])>All</a>
                @foreach ($categories as $category)
                    @php $on = $activeCategory?->is($category); @endphp
                    <a href="{{ route('home', array_filter(['q' => $q, 'category' => $category->slug, 'cuisine' => $activeCuisine?->slug])) }}"
                       @class(['rounded-full border px-3 py-1 text-sm', 'border-orange-600 bg-orange-600 text-white' => $on, 'border-stone-300 bg-white hover:border-orange-400' => ! $on])>{{ $category->name }}</a>
                @endforeach
            </div>
        </section>

        <section aria-labelledby="filter-cuisines" class="mt-6">
            <h2 id="filter-cuisines" class="text-sm font-semibold uppercase tracking-wide text-stone-500">Popular cuisines</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                <a href="{{ route('home', array_filter(['q' => $q, 'category' => $activeCategory?->slug])) }}"
                   @class(['rounded-full border px-3 py-1 text-sm', 'border-stone-800 bg-stone-800 text-white' => ! $activeCuisine, 'border-stone-300 bg-white hover:border-stone-500' => $activeCuisine])>All</a>
                @foreach ($cuisines as $cuisine)
                    @php $on = $activeCuisine?->is($cuisine); @endphp
                    <a href="{{ route('home', array_filter(['q' => $q, 'category' => $activeCategory?->slug, 'cuisine' => $cuisine->slug])) }}"
                       @class(['rounded-full border px-3 py-1 text-sm', 'border-stone-800 bg-stone-800 text-white' => $on, 'border-stone-300 bg-white hover:border-stone-500' => ! $on])>{{ $cuisine->name }}</a>
                @endforeach
                <a href="{{ route('cuisines.index') }}" class="px-3 py-1 text-sm font-medium text-orange-700 hover:underline">All cuisines →</a>
            </div>
        </section>

        <section aria-labelledby="recipes-heading" class="mt-10">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="recipes-heading" class="text-2xl font-bold text-stone-900">
                    @if ($isFiltered)
                        Matching recipes
                    @else
                        All recipes
                    @endif
                </h2>
                <p class="text-sm text-stone-500">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }}</p>
            </div>
            <div class="mt-6">
                @include('partials.recipe-grid', ['recipes' => $recipes])
            </div>
        </section>
    </div>
@endsection
