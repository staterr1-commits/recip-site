@extends('layouts.app')

@section('title', $q !== '' ? 'Search: '.$q : 'Search recipes')
@section('robots', 'noindex,follow')
@section('canonical', route('search'))

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <h1 class="text-3xl font-bold text-stone-900">Search recipes</h1>
        <p class="mt-2 text-stone-600">Search by dish name or ingredient, for example “chicken” or “lentils”.</p>
        <div class="mt-6">
            @include('partials.search-form', ['action' => route('search'), 'q' => $q])
        </div>

        @if ($recipes)
            <p class="mt-8 text-sm text-stone-500">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('result', $recipes->total()) }} for “{{ $q }}”</p>
            <div class="mt-4">
                @include('partials.recipe-grid', ['recipes' => $recipes])
            </div>
        @endif
    </div>
@endsection
