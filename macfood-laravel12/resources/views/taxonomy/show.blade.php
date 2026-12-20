@extends('layouts.app')

@section('title', $title)
@section('description', 'Browse '.$recipes->total().' '.$term->name.' '.($kind === 'cuisine' ? 'cuisine ' : '').'recipes on '.config('app.name').', with clear ingredients and step-by-step instructions.')
{{-- A category or cuisine without a visible recipe is thin content: never indexed (and not in the sitemap). --}}
@section('robots', $recipes->total() === 0 ? 'noindex,follow' : 'index,follow')
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
            <a href="{{ route('home') }}" class="hover:text-orange-700">Home</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route($backRoute) }}" class="hover:text-orange-700">{{ $backLabel }}</a>
            <span aria-hidden="true">/</span>
            <span class="text-stone-700">{{ $term->name }}</span>
        </nav>
        <h1 class="mt-3 text-3xl font-bold text-stone-900">{{ $title }}</h1>
        <p class="mt-2 text-stone-600">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }}</p>
        <div class="mt-8">
            @include('partials.recipe-grid', ['recipes' => $recipes])
        </div>
    </div>
@endsection
