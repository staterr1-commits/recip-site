@extends('layouts.app')

@php
    $steps = $recipe->instructionSteps();
    $schema = $recipe->toSchemaOrg();
@endphp

@section('title', $recipe->title)
@section('description', $recipe->metaDescription())
@section('og_type', 'article')
@section('canonical', route('recipes.show', $recipe))
@unless ($recipe->isIndexable())
    @section('robots', 'noindex,follow')
@endunless

@if ($recipe->isVisibleOnSite(\App\Models\PublicationPermission::SCOPE_STRUCTURED_DATA))
    @push('head')
        <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @endpush
@endif

@section('content')
    <article class="max-w-4xl mx-auto px-4 py-10">
        <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
            <a href="{{ route('home') }}" class="hover:text-orange-700">Home</a>
            @if ($recipe->category)
                <span aria-hidden="true">/</span>
                <a href="{{ route('categories.show', $recipe->category) }}" class="hover:text-orange-700">{{ $recipe->category->name }}</a>
            @endif
            <span aria-hidden="true">/</span>
            <span class="text-stone-700">{{ $recipe->title }}</span>
        </nav>

        <header class="mt-4">
            <h1 class="text-3xl md:text-4xl font-bold text-stone-900">{{ $recipe->title }}</h1>
            <div class="mt-3 flex flex-wrap gap-2 text-sm font-semibold">
                @if ($recipe->category)
                    <a href="{{ route('categories.show', $recipe->category) }}" class="rounded bg-orange-50 px-2.5 py-1 text-orange-700 hover:bg-orange-100">{{ $recipe->category->name }}</a>
                @endif
                @if ($recipe->cuisine)
                    <a href="{{ route('cuisines.show', $recipe->cuisine) }}" class="rounded bg-stone-100 px-2.5 py-1 text-stone-700 hover:bg-stone-200">{{ $recipe->cuisine->name }} cuisine</a>
                @endif
                <span class="rounded bg-stone-100 px-2.5 py-1 text-stone-600">{{ $recipe->ingredients->count() }} ingredients</span>
            </div>
        </header>

        <x-recipe-placeholder :seed="$recipe->category?->slug ?? $recipe->slug" :label="$recipe->title" class="mt-6 aspect-[16/7] rounded-2xl" />

        <div class="mt-10 grid gap-10 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <section aria-labelledby="ingredients-heading">
                <h2 id="ingredients-heading" class="text-xl font-bold text-stone-900">Ingredients</h2>
                <ul class="mt-4 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                    @foreach ($recipe->ingredients as $ingredient)
                        <li class="flex items-baseline justify-between gap-4 px-4 py-2.5">
                            <span class="text-stone-900">{{ $ingredient->name }}</span>
                            @if ($ingredient->quantity)
                                <span class="text-right text-sm text-stone-500">{{ $ingredient->quantity }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            <section aria-labelledby="method-heading">
                <h2 id="method-heading" class="text-xl font-bold text-stone-900">Method</h2>
                <ol class="mt-4 space-y-5">
                    @foreach ($steps as $i => $step)
                        <li class="flex gap-4">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-orange-600 text-sm font-bold text-white" aria-hidden="true">{{ $i + 1 }}</span>
                            <p class="pt-1 leading-relaxed text-stone-700">{{ $step }}</p>
                        </li>
                    @endforeach
                </ol>
            </section>
        </div>

        @if ($recipe->source_name)
            <p class="mt-10 border-t border-stone-200 pt-4 text-sm text-stone-500">Recipe data source: {{ $recipe->source_name }}.</p>
        @endif
    </article>

    @if ($related->isNotEmpty())
        <section aria-labelledby="related-heading" class="max-w-6xl mx-auto px-4">
            <h2 id="related-heading" class="text-2xl font-bold text-stone-900">More {{ $recipe->category?->name }} recipes</h2>
            <div class="mt-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($related as $item)
                    <x-recipe-card :recipe="$item" />
                @endforeach
            </div>
        </section>
    @endif
@endsection
