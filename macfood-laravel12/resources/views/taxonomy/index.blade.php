@extends('layouts.app')

@section('title', $title)
@section('description', $intro.' '.config('app.name').' has '.$items->count().' '.strtolower($title).' to explore.')

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <h1 class="text-3xl font-bold text-stone-900">{{ $title }}</h1>
        <p class="mt-2 text-stone-600">{{ $intro }}</p>

        <ul class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($items as $item)
                <li>
                    <a href="{{ route($route, $item) }}" class="flex items-center gap-4 rounded-xl border border-stone-200 bg-white p-3 shadow-sm hover:shadow-md hover:border-orange-300 transition">
                        <x-recipe-placeholder :seed="$item->slug" :label="$item->name" class="h-16 w-20 shrink-0 rounded-lg" />
                        <span>
                            <span class="block font-semibold text-stone-900">{{ $item->name }}</span>
                            <span class="block text-sm text-stone-500">{{ $item->recipes_count }} {{ \Illuminate\Support\Str::plural('recipe', $item->recipes_count) }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
@endsection
