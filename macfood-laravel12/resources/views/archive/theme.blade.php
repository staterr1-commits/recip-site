@extends('layouts.app')

@section('title', $theme->title.($recipes->currentPage() > 1 ? ' – page '.$recipes->currentPage() : ''))
@section('description', $theme->summary ?: $theme->title.': a themed collection of historical recipes on '.config('app.name').'.')
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Collections', route('archive-recipes.index')], [$theme->title]]" />
        <p class="mf-kicker">Themed collection</p>
        <h1 class="mf-h1">{{ $theme->title }}</h1>
        @if ($theme->summary)<p class="mf-lead">{{ $theme->summary }}</p>@endif
        @if ($theme->intro)<div class="mf-prose" style="max-width:760px;margin-top:14px">{!! nl2br(e($theme->intro)) !!}</div>@endif
        <p class="mf-muted" style="margin-top:20px">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }} · <a href="{{ route('archive-recipes.browse', ['theme' => $theme->slug]) }}">Filter this collection</a></p>
        <ul class="mf-grid">@foreach ($recipes as $recipe)<li><x-historical-recipe-card :recipe="$recipe" /></li>@endforeach</ul>
        {{ $recipes->onEachSide(1)->links() }}
    </div>
@endsection
