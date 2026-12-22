@extends('layouts.app')

@section('title', $title)
@section('description', 'Browse '.$recipes->total().' '.$term->name.' '.($kind === 'cuisine' ? 'cuisine ' : '').'recipes on '.config('app.name').', with clear ingredients and step-by-step instructions.')
{{-- A category or cuisine without a visible recipe is thin content: never indexed (and not in the sitemap). --}}
@section('robots', $recipes->total() === 0 ? 'noindex,follow' : 'index,follow')
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))

@section('content')
    <div class="mf-wrap">
        <x-breadcrumbs :items="[['Home', route('home')], [$backLabel, route($backRoute)], [$term->name]]" />
        <h1 class="mf-h1">{{ $title }}</h1>
        <p class="mf-muted">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }}</p>
        <div style="margin-top:20px">@include('partials.recipe-grid', ['recipes' => $recipes])</div>
    </div>
@endsection
