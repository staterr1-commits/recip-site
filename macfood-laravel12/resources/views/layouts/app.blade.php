@php
    $pageTitle = trim($__env->yieldContent('title'));
    $fullTitle = $pageTitle !== '' ? $pageTitle.' | '.config('app.name') : config('app.name').' — Simple recipes from around the world';
    $description = trim($__env->yieldContent('description')) ?: 'MacFood is a free recipe collection with clear ingredients and step-by-step instructions from cuisines around the world.';
    $canonical = trim($__env->yieldContent('canonical')) ?: url()->current();
    $robots = trim($__env->yieldContent('robots')) ?: 'index,follow';
    // Ads only after a separate decision of the owner (macfood.adsense_allowed).
    $adsenseClient = config('macfood.adsense_allowed') === true ? config('macfood.adsense_client') : null;
    $nav = [
        ['label' => 'Home', 'route' => 'home', 'active' => 'home'],
        ['label' => 'Categories', 'route' => 'categories.index', 'active' => 'categories.*'],
        ['label' => 'Cuisines', 'route' => 'cuisines.index', 'active' => 'cuisines.*'],
        ['label' => 'Historical recipes', 'route' => 'archive-recipes.index', 'active' => 'archive-recipes.*'],
        ['label' => 'Search', 'route' => 'search', 'active' => 'search'],
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $fullTitle }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="robots" content="{{ $robots }}">
    <link rel="canonical" href="{{ $canonical }}">

    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:title" content="{{ $pageTitle !== '' ? $pageTitle : config('app.name') }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ asset('images/recipe-placeholder.svg') }}">
    <meta name="twitter:card" content="summary">

    <link rel="icon" href="{{ asset('favicon.ico') }}">

    {{-- Styles come only from this site (npm run build). There is no CDN fallback:
         without a build the page stays readable as plain HTML. --}}
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif

    @if ($adsenseClient && preg_match('/^ca-pub-\d{10,20}$/', $adsenseClient))
        <script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client={{ $adsenseClient }}" crossorigin="anonymous"></script>
    @endif

    @stack('head')
</head>
<body class="min-h-screen flex flex-col bg-stone-50 text-stone-800 antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 bg-white px-3 py-2 rounded shadow">Skip to content</a>

    <header class="bg-white border-b border-stone-200">
        <div class="max-w-6xl mx-auto px-4 py-4 flex flex-wrap items-center justify-between gap-4">
            <a href="{{ route('home') }}" class="flex items-center gap-2 text-xl font-bold text-stone-900">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-full bg-orange-600 text-white" aria-hidden="true">M</span>
                {{ config('app.name') }}
            </a>
            <nav aria-label="Main">
                <ul class="flex flex-wrap gap-1 text-sm font-medium">
                    @foreach ($nav as $item)
                        @php $isActive = request()->routeIs($item['active']); @endphp
                        <li>
                            <a href="{{ route($item['route']) }}"
                               @class([
                                   'px-3 py-2 rounded-md block',
                                   'bg-orange-50 text-orange-700' => $isActive,
                                   'text-stone-600 hover:text-stone-900 hover:bg-stone-100' => ! $isActive,
                               ])
                               @if ($isActive) aria-current="page" @endif>{{ $item['label'] }}</a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        </div>
    </header>

    <main id="main" class="flex-1">
        @yield('content')
    </main>

    <footer class="mt-16 bg-stone-900 text-stone-300">
        <div class="max-w-6xl mx-auto px-4 py-10 grid gap-8 md:grid-cols-3">
            <div>
                <p class="text-lg font-semibold text-white">{{ config('app.name') }}</p>
                <p class="mt-2 text-sm text-stone-400">Clear ingredients and step-by-step instructions, without the clutter.</p>
            </div>
            <nav aria-label="Site">
                <p class="text-sm font-semibold text-white">Explore</p>
                <ul class="mt-2 space-y-1 text-sm">
                    <li><a class="hover:text-white" href="{{ route('categories.index') }}">Categories</a></li>
                    <li><a class="hover:text-white" href="{{ route('cuisines.index') }}">Cuisines</a></li>
                    <li><a class="hover:text-white" href="{{ route('archive-recipes.index') }}">Historical recipes</a></li>
                    <li><a class="hover:text-white" href="{{ route('search') }}">Search</a></li>
                </ul>
            </nav>
            <nav aria-label="Legal">
                <p class="text-sm font-semibold text-white">About &amp; legal</p>
                <ul class="mt-2 space-y-1 text-sm">
                    <li><a class="hover:text-white" href="{{ route('about') }}">About</a></li>
                    <li><a class="hover:text-white" href="{{ route('contact') }}">Contact</a></li>
                    <li><a class="hover:text-white" href="{{ route('privacy') }}">Privacy Policy</a></li>
                    <li><a class="hover:text-white" href="{{ route('terms') }}">Terms of Use</a></li>
                </ul>
            </nav>
        </div>
        <div class="border-t border-stone-800">
            <p class="max-w-6xl mx-auto px-4 py-4 text-xs text-stone-500">&copy; {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</p>
        </div>
    </footer>
</body>
</html>
