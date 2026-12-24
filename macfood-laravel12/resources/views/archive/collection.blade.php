@extends('layouts.app')

@php $name = $name ?? $label; @endphp
@section('title', $name.' — historical recipes'.($recipes->currentPage() > 1 ? ', page '.$recipes->currentPage() : ''))
@section('description', 'The '.$name.' collection: '.number_format($recipes->total()).' historical recipes from old cookbooks on '.config('app.name').', each with the book it comes from.'.($recipes->currentPage() > 1 ? ' Page '.$recipes->currentPage().'.' : ''))
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Historical recipes', route('archive-recipes.index')], [$label]]" />
        <div class="mf-cat-head">
            <h1 class="mf-h1">{{ $label }} historical recipes</h1>
            <a class="mf-btn mf-btn-ghost mf-btn-sm" href="{{ route('archive-recipes.browse', ['collection' => $collection]) }}">Search in this collection</a>
        </div>
        <p class="mf-muted">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }} from old cookbooks</p>
        <ul class="mf-grid" style="margin-top:20px">
            @foreach ($recipes as $recipe)<li><x-historical-recipe-card :recipe="$recipe" /></li>@endforeach
        </ul>
        {{ $recipes->onEachSide(1)->links() }}
    </div>
@endsection
