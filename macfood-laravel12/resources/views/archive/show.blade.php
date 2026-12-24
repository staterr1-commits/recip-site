@extends('layouts.app')

@php
    $preview = $preview ?? false;
    // Metadata-only records keep no text; only the owner preview can reach them.
    $textless = $textless ?? false;
    $title = $recipe->displayTitle();
    $original = $recipe->originalTitleForDisplay();
    // The original as the page reads it (ArchiveRecipe::readingLines).
    [$ingredients, $steps] = $recipe->readingLines();
    // An approved edition is shown only while it still matches the archived
    // original it was made from; the original stays one click away.
    $edition = $recipe->shownEdition();
    [$shownIngredients, $shownSteps] = $recipe->shownLines();
    $attribution = $recipe->attribution();
    $year = $attribution->editionYearForDisplay();
    $book = $attribution->titleForDisplay();
    $author = $attribution->authorLine();
    $culture = $recipe->cultureLabel();
    // Titles that several records share carry the book and year (title_suffix).
    $pageTitle = $recipe->publicTitle($recipe->shownTitle());
    $headTitle = $pageTitle;
@endphp

{{-- A one-word title ("Absinthe") says what kind of page it is in search results. --}}
@section('title', mb_strlen($pageTitle) < 25 ? $pageTitle.' — historical recipe' : $pageTitle)
@section('description', $recipe->metaDescription())
@section('og_type', 'article')
@section('canonical', $preview ? route('home') : $recipe->url())
@if ($preview)
    @section('robots', 'noindex,nofollow')
    @push('banner')<div class="mf-banner"><b>Owner preview</b> · Not public · status: {{ $recipe->status }} · the publication gate decides what visitors see · <a href="{{ route('admin.catalog.show', $recipe) }}">Back to the record</a></div>@endpush
@endif

{{-- Recipe markup only for a record that reads as a recipe (App\Seo\Content\RecipeMarkupQuality). --}}
@if (! $preview && $recipe->allowsStructuredData() && \App\Seo\Content\RecipeMarkupQuality::fitForRecipeMarkup(array_values($shownIngredients), array_values($shownSteps)))
    @push('head')
        <script type="application/ld+json">{!! json_encode($recipe->toSchemaOrg(array_values($shownIngredients), array_values($shownSteps)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @endpush
@endif

@section('content')
    <article class="mf-wrap">
        <x-breadcrumbs :back="\App\Support\Navigation\BackLink::fromReferrer()" :schema="! $preview && $recipe->allowsStructuredData()" :items="[
            ['Home', route('home')],
            ['Historical recipes', route('archive-recipes.index')],
            [$recipe->collectionLabel(), $recipe->collectionUrl()],
            [$pageTitle],
        ]" />

        <header class="mf-rhead">
            <div>
                <p class="mf-kicker">Historical recipe{{ $year ? ' · '.$year : '' }}</p>
                <div class="mf-chips">
                    @if ($culture && ($cuisineUrl = \App\Support\Catalog\CatalogDirectory::urlFor($recipe->culture)))<a class="mf-chip" href="{{ $cuisineUrl }}">{{ $culture }}</a>@elseif ($culture)<span class="mf-chip">{{ $culture }}</span>@endif
                    @if ($recipe->collectionLabel() !== $culture)<a class="mf-chip" href="{{ $recipe->collectionUrl() }}">{{ $recipe->collectionLabel() }}</a>@endif
                </div>
                <h1 class="mf-h1">{{ $headTitle }}</h1>
                @if ($original)<p class="mf-orig">{{ $original }}</p>@endif
                @if ($book)
                    <p class="mf-from">From <cite>{{ $book }}</cite>{{ $author ? (str_starts_with($author, 'attributed') ? ', ' : ' by ').$author : '' }}{{ $year ? ', '.$year : '' }}</p>
                @endif
                <div class="mf-glance" aria-label="At a glance">
                    @if ($shownIngredients)<div><b>{{ count($shownIngredients) }}</b><span>{{ \Illuminate\Support\Str::plural('ingredient', count($shownIngredients)) }}</span></div>@else<div><b>—</b><span>ingredients given in the method</span></div>@endif
                    <div><b>{{ count($shownSteps) }}</b><span>{{ \Illuminate\Support\Str::plural('step', count($shownSteps)) }}</span></div>
                    <div><b>—</b><span>time not stated in the source</span></div>
                </div>
                <div class="mf-actions">
                    <button class="mf-btn" type="button" data-print>
                        <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4v-7h16v7h-2M8 14h8v7H8z"/></svg> Print
                    </button>
                    <button class="mf-btn mf-btn-ghost" type="button" data-copy="{{ $recipe->pageUrl() ?? url()->current() }}">
                        <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/></svg> <span>Copy link</span>
                    </button>
                    <a class="mf-btn mf-btn-ghost" href="#source-heading">Source</a>
                </div>
            </div>
            <x-recipe-image :recipe="$recipe" :seed="$recipe->collection" :label="$title" />
        </header>

        @if ($edition)
            <div class="mf-note">
                <h2>Edited text · edition {{ $edition->version }}</h2>
                <p>@if ($edition->editor_notes){{ $edition->editor_notes }}@else The editors adjusted this text for reading. @endif The original transcription is kept unchanged below.</p>
            </div>
        @endif

        @if ($textless)
            <div class="mf-empty"><b>Text not stored for this source.</b>Only the bibliographic record is kept for this book.</div>
        @else
        <div class="mf-tabs" role="tablist" aria-label="Recipe" data-tabs>
            <button role="tab" type="button" aria-selected="true" aria-controls="panel-ingredients" data-tab="ingredients">Ingredients <small>{{ count($shownIngredients) }}</small></button>
            <button role="tab" type="button" aria-selected="false" aria-controls="panel-method" data-tab="method">Method <small>{{ count($shownSteps) }}</small></button>
        </div>
        <div class="mf-rbody">
            <section class="mf-ing" id="panel-ingredients" data-panel="ingredients" aria-labelledby="ingredients-heading">
                <div class="h"><h2 id="ingredients-heading">Ingredients</h2><small>{{ $edition ? 'edited' : 'as in the source' }}</small></div>
                @if ($shownIngredients)
                    <ul data-remember="ingredients">
                        @foreach ($shownIngredients as $ingredient)
                            <li><label><input type="checkbox"><span>{{ $ingredient }}</span></label></li>
                        @endforeach
                    </ul>
                    <button class="mf-linkbtn" type="button" data-reset="panel-ingredients">Clear ticks</button>
                @else
                    <p class="mf-muted">The original recipe does not list ingredients separately. The quantities are given in the method.</p>
                @endif
            </section>

            <section class="mf-method" id="panel-method" data-panel="method" aria-labelledby="method-heading">
                <h2 id="method-heading">Method</h2>
                <p class="mf-hint">Tap a step to mark it done.</p>
                <ol class="mf-steps" data-steps>
                    @foreach ($shownSteps as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ol>
                @if ($edition)
                    <details class="mf-box" style="margin-top:18px">
                        <summary style="cursor:pointer;font-weight:600">Original text (transcription)</summary>
                        @if ($ingredients)
                            <h3 style="font-size:17px;margin-top:14px">Ingredients</h3>
                            <ul class="mf-prose" style="list-style:disc;padding-left:1.4em">@foreach ($ingredients as $line)<li>{{ $line }}</li>@endforeach</ul>
                        @endif
                        <h3 style="font-size:17px;margin-top:14px">Method</h3>
                        <ol class="mf-prose" style="list-style:decimal;padding-left:1.4em">@foreach ($steps as $line)<li>{{ $line }}</li>@endforeach</ol>
                    </details>
                @endif
            </section>
        </div>

        @endif

        <aside class="mf-note" aria-labelledby="historical-note-heading">
            <h2 id="historical-note-heading">A note on historical recipes</h2>
            <p>This recipe comes from an old cookbook. Ingredients, measures, oven heats and cooking times follow the original and may differ from modern practice. Please follow current food-safety guidance when you cook it.</p>
        </aside>

        <div class="mf-panels">
            <x-attribution-block :attribution="$attribution" class="mf-panel" />
            <x-rights-block :attribution="$attribution" class="mf-panel" />
            <section class="mf-panel" aria-labelledby="corrections-heading">
                <h2 id="corrections-heading">Corrections</h2>
                <p>Found a mistake in the transcription? <a href="{{ route('contact') }}">Tell us</a> and we will check it against the source.</p>
            </section>
        </div>

        @if (($related ?? collect())->isNotEmpty())
            <section class="mf-sec mf-related" aria-labelledby="related-heading">
                <div class="mf-sec-h"><h2 id="related-heading" class="mf-h2">Related historical recipes</h2><a href="{{ $recipe->collectionUrl() }}">More from this collection →</a></div>
                <ul class="mf-grid">
                    @foreach ($related as $other)
                        @if ($other->pageUrl())<li><x-historical-recipe-card :recipe="$other" /></li>@endif
                    @endforeach
                </ul>
            </section>
        @endif
    </article>
@endsection
