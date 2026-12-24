@extends('layouts.app')

@section('title', $label.' historical recipes'.($recipes->currentPage() > 1 ? ' – page '.$recipes->currentPage() : ''))
@section('description', $label.' historical recipes from old cookbooks on '.config('app.name').'. Each recipe credits the book it comes from.'.($recipes->currentPage() > 1 ? ' Page '.$recipes->currentPage().'.' : ''))
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))
@if ($recipes->total() === 0)
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], ['Cuisines', route('archive-recipes.cuisines')], [$label]]" />
        <div class="mf-cat-head">
            <h1 class="mf-h1">{{ $label }} historical recipes</h1>
            @if ($recipes->total() > 0)<a class="mf-btn mf-btn-ghost mf-btn-sm" href="{{ route('archive-recipes.browse', ['culture' => $culture]) }}">Search and filter</a>@endif
        </div>
        @if ($collections)
            <div class="mf-chips" aria-label="Collections of this cuisine" style="margin:6px 0 18px">
                @foreach ($collections as $c)<span class="mf-chip">{{ \App\Models\ArchiveRecipe::labelForCollection($c) }}</span>@endforeach
            </div>
        @endif
        @if ($recipes->isEmpty())
            <div class="mf-empty"><b>No published {{ $label }} recipes yet.</b>They will appear here once their sources have been checked. <a href="{{ route('archive-recipes.cuisines') }}">Other cuisines</a></div>
        @else
            <p class="mf-muted">{{ number_format($recipes->total()) }} {{ $label }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }} in all collections</p>
            <ul class="mf-grid">@foreach ($recipes as $recipe)<li><x-historical-recipe-card :recipe="$recipe" /></li>@endforeach</ul>
            {{ $recipes->onEachSide(1)->links() }}
        @endif
    </div>
@endsection
