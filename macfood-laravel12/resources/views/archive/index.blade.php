@extends('layouts.app')

@section('title', 'Historical recipe collections')
@section('description', 'Historical recipes from old cookbooks, grouped by collection and cuisine. Every recipe credits the book it comes from.')
@if ($collections->isEmpty())
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Historical recipes']]" />
        <h1 class="mf-h1">Historical recipes</h1>
        <p class="mf-lead">Recipes from old cookbooks, grouped by collection. Every recipe names the book it comes from and keeps the title as it was printed. A year or an author is shown only once it has been checked.</p>

        @if ($collections->isEmpty())
            <div class="mf-empty" style="margin-top:28px"><b>Coming soon</b>Historical recipes are being prepared and will appear here soon.</div>
        @else
            <p class="mf-muted">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('recipe', $total) }} in {{ $collections->count() }} {{ \Illuminate\Support\Str::plural('collection', $collections->count()) }}</p>
            <p><a class="mf-btn" href="{{ route('archive-recipes.browse') }}">Browse and filter all historical recipes</a></p>
            <section class="mf-sec" aria-labelledby="h-colls">
                <h2 id="h-colls" class="mf-h2">Collections</h2>
                <ul class="mf-grid">
                    @foreach ($collections as $item)
                        <li><a class="mf-rc" href="{{ $item->url }}">
                            <span class="mf-tag">{{ config('archive_catalog.cultures.'.(config('archive_catalog.collections.'.$item->slug.'.culture') ?? ''), 'Collection') }}</span>
                            <span class="t">{{ $item->label }}</span>
                            <span class="from">{{ number_format($item->count) }} {{ \Illuminate\Support\Str::plural('recipe', $item->count) }}</span>
                        </a></li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if (($themes ?? collect())->isNotEmpty())
            <section class="mf-sec" aria-labelledby="h-themes">
                <h2 id="h-themes" class="mf-h2">Themed collections</h2>
                <div class="mf-themes is-few">
                    @foreach ($themes as $theme)
                        <a class="mf-theme" href="{{ $theme->url() }}"><span class="mf-tag">Collection</span><h3>{{ $theme->title }}</h3>@if ($theme->summary)<p>{{ $theme->summary }}</p>@endif</a>
                    @endforeach
                </div>
            </section>
        @endif

        <p style="margin-top:30px"><a href="{{ route('archive-recipes.cuisines') }}">Cuisines of the world →</a></p>
    </div>
@endsection
