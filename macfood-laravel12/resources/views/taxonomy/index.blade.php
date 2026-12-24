@extends('layouts.app')

@section('title', $title)
@section('description', ! $recipesListed
    ? $intro.' Modern recipes are not published yet; the historical recipe archive is open.'
    : $intro.' '.config('app.name').' has '.$items->count().' '.strtolower($title).' to explore.')
{{-- No published modern recipe yet: an empty index stays out of search engines. --}}
@section('robots', ! $recipesListed ? 'noindex,follow' : 'index,follow')

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], [$title]]" />
        <h1 class="mf-h1">{{ $title }}</h1>
        <p class="mf-lead">{{ $intro }}</p>
        @if (! $recipesListed)
            <p class="mf-lead">Modern recipes are not published yet. Meanwhile, explore the <a href="{{ route('archive-recipes.cuisines') }}">historical recipes by cuisine</a>.</p>
        @endif
        <ul class="mf-grid" style="margin-top:24px">
            @foreach ($items as $item)
                <li><a class="mf-rc" href="{{ route($route, $item) }}" style="min-height:0">
                    <span class="t">{{ $item->name }}</span>
                    <span class="from">{{ $item->recipes_count }} {{ \Illuminate\Support\Str::plural('recipe', $item->recipes_count) }}</span>
                </a></li>
            @endforeach
        </ul>
    </div>
@endsection
