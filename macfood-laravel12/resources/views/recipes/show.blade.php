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
    <article class="mf-wrap">
        <x-breadcrumbs :back="\App\Support\Navigation\BackLink::fromReferrer()" :schema="$recipe->isVisibleOnSite(\App\Models\PublicationPermission::SCOPE_STRUCTURED_DATA)" :items="array_values(array_filter([
            ['Home', route('home')],
            $recipe->category ? [$recipe->category->name, route('categories.show', $recipe->category)] : null,
            [$recipe->title],
        ]))" />

        <header class="mf-rhead">
            <div>
                <p class="mf-kicker">Modern recipe</p>
                <div class="mf-chips">
                    @if ($recipe->category)<a href="{{ route('categories.show', $recipe->category) }}" class="mf-chip">{{ $recipe->category->name }}</a>@endif
                    @if ($recipe->cuisine)<a href="{{ route('cuisines.show', $recipe->cuisine) }}" class="mf-chip">{{ $recipe->cuisine->name }} cuisine</a>@endif
                </div>
                <h1 class="mf-h1">{{ $recipe->title }}</h1>
                <div class="mf-glance" aria-label="At a glance">
                    <div><b>{{ $recipe->ingredients->count() }}</b><span>ingredients</span></div>
                    <div><b>{{ count($steps) }}</b><span>{{ \Illuminate\Support\Str::plural('step', count($steps)) }}</span></div>
                </div>
                <div class="mf-actions">
                    <button class="mf-btn" type="button" data-print><svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4v-7h16v7h-2M8 14h8v7H8z"/></svg> Print</button>
                    <button class="mf-btn mf-btn-ghost" type="button" data-copy="{{ route('recipes.show', $recipe) }}"><span>Copy link</span></button>
                </div>
            </div>
            <x-recipe-image :recipe="$recipe" :seed="$recipe->category?->slug ?? $recipe->slug" :label="$recipe->title" />
        </header>

        <div class="mf-tabs" role="tablist" aria-label="Recipe" data-tabs>
            <button role="tab" type="button" aria-selected="true" aria-controls="panel-ingredients" data-tab="ingredients">Ingredients <small>{{ $recipe->ingredients->count() }}</small></button>
            <button role="tab" type="button" aria-selected="false" aria-controls="panel-method" data-tab="method">Method <small>{{ count($steps) }}</small></button>
        </div>
        <div class="mf-rbody">
            <section class="mf-ing" id="panel-ingredients" data-panel="ingredients" aria-labelledby="ingredients-heading">
                <div class="h"><h2 id="ingredients-heading">Ingredients</h2></div>
                <ul data-remember="ingredients">
                    @foreach ($recipe->ingredients as $ingredient)
                        <li><label><input type="checkbox"><span>{{ $ingredient->name }}@if ($ingredient->quantity) <span class="mf-muted">— {{ $ingredient->quantity }}</span>@endif</span></label></li>
                    @endforeach
                </ul>
                <button class="mf-linkbtn" type="button" data-reset="panel-ingredients">Clear ticks</button>
            </section>
            <section class="mf-method" id="panel-method" data-panel="method" aria-labelledby="method-heading">
                <h2 id="method-heading">Method</h2>
                <p class="mf-hint">Tap a step to mark it done.</p>
                <ol class="mf-steps" data-steps>
                    @foreach ($steps as $step)<li>{{ $step }}</li>@endforeach
                </ol>
            </section>
        </div>

        @if ($recipe->source_name)
            <p class="mf-muted" style="border-top:1px solid var(--mf-line);padding-top:14px;margin-top:30px;font-size:14px">Recipe data source: {{ $recipe->source_name }}.</p>
        @endif
    </article>

    @if ($related->isNotEmpty())
        <section class="mf-wrap mf-sec mf-related" aria-labelledby="related-heading">
            <h2 id="related-heading" class="mf-h2">More {{ $recipe->category?->name }} recipes</h2>
            <ul class="mf-grid">
                @foreach ($related as $item)<li><x-recipe-card :recipe="$item" /></li>@endforeach
            </ul>
        </section>
    @endif
@endsection
