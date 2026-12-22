@extends('layouts.app')

@section('title', 'Cuisines of the world')
@section('description', 'Historical recipes from old cookbooks of '.count(config('archive_catalog.cultures')).' cuisines, grouped by region.')
@if ($total === 0)
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Historical recipes', route('archive-recipes.index')], ['Cuisines']]" />
        <h1 class="mf-h1">Cuisines of the world</h1>
        <p class="mf-lead">Historical recipes from {{ count(config('archive_catalog.cultures')) }} cuisines, grouped by region.@if ($total === 0) Recipes appear in each cuisine once their sources have been checked.@endif</p>
        <div style="margin-top:28px">@include('archive.partials.regions', ['regions' => $regions, 'level' => 2])</div>
    </div>
@endsection
