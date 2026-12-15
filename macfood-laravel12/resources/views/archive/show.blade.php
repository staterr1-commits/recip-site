@extends('layouts.app')

@php
    $title = $recipe->displayTitle();
    $ingredients = $recipe->ingredientLines();
    $steps = $recipe->directionSteps();
    $sourceLink = $recipe->sourceLink();
    $sourceSite = $recipe->sourceSiteName();
@endphp

@section('title', $title)
@section('description', $recipe->metaDescription())
@section('og_type', 'article')
@section('canonical', $recipe->url())

@push('head')
    <script type="application/ld+json">{!! json_encode($recipe->toSchemaOrg(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endpush

@section('content')
    <article class="max-w-4xl mx-auto px-4 py-10">
        <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
            <a href="{{ route('home') }}" class="hover:text-orange-700">Home</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('archive-recipes.index') }}" class="hover:text-orange-700">Historical recipes</a>
            <span aria-hidden="true">/</span>
            <a href="{{ $recipe->collectionUrl() }}" class="hover:text-orange-700">{{ $recipe->collectionLabel() }}</a>
            <span aria-hidden="true">/</span>
            <span class="text-stone-700">{{ $title }}</span>
        </nav>

        <header class="mt-4">
            <p class="text-sm font-semibold uppercase tracking-wide text-amber-700">Historical recipe · {{ $recipe->source_year }}</p>
            <h1 class="mt-1 text-3xl md:text-4xl font-bold text-stone-900">{{ $title }}</h1>
            <p class="mt-2 text-stone-600">
                From <cite class="font-medium not-italic text-stone-800">{{ $recipe->source_title }}</cite>{{ $recipe->source_author ? ' by '.$recipe->source_author : '' }}, {{ $recipe->source_year }}
            </p>
            <div class="mt-3 flex flex-wrap gap-2 text-sm font-semibold">
                <span class="rounded bg-amber-50 px-2.5 py-1 text-amber-800">{{ $recipe->collectionLabel() }}</span>
                <span class="rounded bg-stone-100 px-2.5 py-1 text-stone-600">{{ count($ingredients) }} {{ \Illuminate\Support\Str::plural('ingredient', count($ingredients)) }}</span>
                <span class="rounded bg-stone-100 px-2.5 py-1 text-stone-600">{{ count($steps) }} {{ \Illuminate\Support\Str::plural('step', count($steps)) }}</span>
            </div>
        </header>

        <x-recipe-placeholder :seed="$recipe->collection" :label="$title" class="mt-6 aspect-[16/7] rounded-2xl" />

        <div class="mt-10 grid gap-10 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <section aria-labelledby="ingredients-heading">
                <h2 id="ingredients-heading" class="text-xl font-bold text-stone-900">Ingredients</h2>
                @if ($ingredients)
                    <ul class="mt-4 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                        @foreach ($ingredients as $ingredient)
                            <li class="px-4 py-2.5 text-stone-900">{{ $ingredient }}</li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-4 text-stone-500">The original recipe does not list ingredients separately.</p>
                @endif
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

        <aside aria-labelledby="historical-note-heading" class="mt-10 rounded-xl border border-amber-200 bg-amber-50 p-5">
            <h2 id="historical-note-heading" class="font-bold text-amber-900">A note on historical recipes</h2>
            <p class="mt-2 text-sm leading-relaxed text-amber-900">
                This recipe comes from a book published in {{ $recipe->source_year }}. Ingredients, measures, oven heats and cooking times
                follow the original and may differ from modern practice. Please follow current food-safety guidance when you cook it.
            </p>
        </aside>

        <section aria-labelledby="source-heading" class="mt-6 rounded-xl border border-stone-200 bg-white p-5">
            <h2 id="source-heading" class="text-lg font-bold text-stone-900">Source</h2>
            <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
                <dt class="font-semibold text-stone-500">Book</dt>
                <dd class="text-stone-900"><cite class="not-italic">{{ $recipe->source_title }}</cite></dd>
                <dt class="font-semibold text-stone-500">Author</dt>
                <dd class="text-stone-900">{{ $recipe->source_author ?: 'Not named in the book' }}</dd>
                <dt class="font-semibold text-stone-500">Published</dt>
                <dd class="text-stone-900">{{ $recipe->source_year }}</dd>
                @if ($sourceLink)
                    <dt class="font-semibold text-stone-500">Original</dt>
                    <dd><a href="{{ $sourceLink }}" rel="noopener" class="font-medium text-orange-700 underline hover:text-orange-800">Read the original book on {{ $sourceSite }}</a></dd>
                @endif
            </dl>
            <p class="mt-4 border-t border-stone-200 pt-4 text-sm leading-relaxed text-stone-600">
                The original book is in the public domain. The recipe title is kept as in the book;
                the text was arranged into an ingredient list and numbered steps by
                <a href="https://github.com/AdamBouhmad/open-recipe-archive" rel="noopener" class="text-orange-700 underline hover:text-orange-800">open-recipe-archive</a>
                (released under the Unlicense).
            </p>
        </section>
    </article>
@endsection
