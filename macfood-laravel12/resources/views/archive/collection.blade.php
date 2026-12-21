@extends('layouts.app')

@section('title', $label.' historical recipes'.($recipes->currentPage() > 1 ? ' – page '.$recipes->currentPage() : ''))
@section('description', 'Browse '.number_format($recipes->total()).' '.$label.' historical recipes from old cookbooks on '.config('app.name').'. Each recipe credits the book it comes from.')
@section('canonical', url()->current().($recipes->currentPage() > 1 ? '?page='.$recipes->currentPage() : ''))

@section('content')
    <div class="max-w-6xl mx-auto px-4 py-10">
        <nav aria-label="Breadcrumb" class="text-sm text-stone-500">
            <a href="{{ route('home') }}" class="hover:text-orange-700">Home</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('archive-recipes.index') }}" class="hover:text-orange-700">Historical recipes</a>
            <span aria-hidden="true">/</span>
            <span class="text-stone-700">{{ $label }}</span>
        </nav>
        <h1 class="mt-3 text-3xl font-bold text-stone-900">{{ $label }} historical recipes</h1>
        <p class="mt-2 text-stone-600">{{ number_format($recipes->total()) }} {{ \Illuminate\Support\Str::plural('recipe', $recipes->total()) }} from old cookbooks</p>

        <ul class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($recipes as $recipe)
                @php
                    $attribution = $recipe->attribution();
                    $year = $attribution->editionYearForDisplay();
                    $book = $attribution->titleForDisplay();
                    // A record whose stored slug gives no URL is listed without a link.
                    $url = $recipe->pageUrl();
                    $tag = $url !== null ? 'a' : 'div';
                @endphp
                <li>
                    <{{ $tag }} @if ($url !== null) href="{{ $url }}" @endif class="block h-full rounded-xl border border-stone-200 bg-white p-4 shadow-sm hover:shadow-md hover:border-amber-300 transition">
                        @if ($year)
                            <span class="block text-xs font-semibold uppercase tracking-wide text-amber-700">{{ $year }}</span>
                        @endif
                        <span class="mt-1 block font-semibold text-stone-900 break-words">{{ $recipe->displayTitle() }}</span>
                        @if ($book)
                            <span class="mt-1 block text-sm text-stone-500 break-words">{{ $book }}</span>
                        @endif
                    </{{ $tag }}>
                </li>
            @endforeach
        </ul>

        <div class="mt-10">
            {{ $recipes->onEachSide(1)->links() }}
        </div>
    </div>
@endsection
