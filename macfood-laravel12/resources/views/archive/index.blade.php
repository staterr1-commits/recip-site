@extends('layouts.app')

@section('title', 'Historical recipes')
@section('description', 'Historical recipes from old cookbooks, grouped by collection. Every recipe credits the book it comes from.')
@if ($collections->isEmpty())
    @section('robots', 'noindex,follow')
@endif

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
            <a href="{{ route('home') }}" class="hover:text-orange-700">Home</a>
            <span aria-hidden="true">/</span>
            <span class="text-stone-700">Historical recipes</span>
        </nav>
        <h1 class="mt-3 text-3xl font-bold text-stone-900">Historical recipes</h1>
        <p class="mt-2 max-w-3xl text-stone-600">Recipes from old cookbooks, grouped by collection. Every recipe names the book it comes from and keeps the title as it was printed. A year or an author is shown only once it has been checked.</p>

        @if ($collections->isEmpty())
            <p class="mt-8 rounded-lg border border-dashed border-stone-300 bg-white p-8 text-center text-stone-500">Historical recipes are being prepared and will appear here soon.</p>
        @else
            <p class="mt-1 text-sm text-stone-500">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('recipe', $total) }} in {{ $collections->count() }} {{ \Illuminate\Support\Str::plural('collection', $collections->count()) }}</p>
            <ul class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($collections as $item)
                    <li>
                        <a href="{{ $item->url }}" class="flex items-center gap-4 rounded-xl border border-stone-200 bg-white p-3 shadow-sm hover:shadow-md hover:border-amber-300 transition">
                            <x-recipe-placeholder :seed="$item->slug" :label="$item->label" class="h-16 w-20 shrink-0 rounded-lg" />
                            <span>
                                <span class="block font-semibold text-stone-900">{{ $item->label }}</span>
                                <span class="block text-sm text-stone-500">{{ number_format($item->count) }} {{ \Illuminate\Support\Str::plural('recipe', $item->count) }}</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
