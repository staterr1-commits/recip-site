@php
    // @section('title', $value) stores the value already escaped and the
    // tags below escape it again: decode once so "Miss Leslie's" is not
    // shown as "Miss Leslie&#039;s" in the tab, search results and shares.
    $section = fn (string $name) => trim(html_entity_decode($__env->yieldContent($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $pageTitle = $section('title');
    $fullTitle = $pageTitle !== '' ? $pageTitle.' | '.config('app.name') : config('app.name').' — Simple recipes from around the world';
    // Search results show about 65 characters: a long page title (a shared
    // recipe title with its book) drops the brand, then is cut at a word.
    // The book name inside the brackets is shortened first, so the year and
    // "no. N" that tell shared titles apart stay at the end.
    if (mb_strlen($fullTitle) > 65) {
        $fullTitle = \App\Support\Seo\TitleFit::fit($pageTitle, 65);
    }
    $description = $section('description') ?: 'MacFood is a free recipe collection with clear ingredients and step-by-step instructions from cuisines around the world.';
    $canonical = $section('canonical') ?: url()->current();
    $robots = $section('robots') ?: 'index,follow';
    // Not indexable (staging, config macfood.indexable): nothing is indexed.
    if (config('macfood.indexable') !== true) {
        $robots = 'noindex,nofollow';
    }
    // Ads only after a separate decision of the owner (macfood.adsense_allowed).
    // Never on an owner preview (admin area).
    $adsenseClient = config('macfood.adsense_allowed') === true && ! request()->is('admin/*') ? config('macfood.adsense_client') : null;
    $nav = \App\Support\Navigation\SiteNavigation::items('primary');
    $explore = \App\Support\Navigation\SiteNavigation::items('explore');
    $legal = \App\Support\Navigation\SiteNavigation::items('legal');
    $searchIcon = '<svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#11130e">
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
<body>
    <a href="#main" class="mf-skip">Skip to content</a>
    @stack('banner')

    <header class="mf-header">
        <div class="mf-wrap">
            <a href="{{ route('home') }}" class="mf-logo" aria-label="{{ config('app.name') }} home">Mac<span>Food</span></a>
            <nav class="mf-nav" aria-label="Main">
                @foreach ($nav as $item)
                    <a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a>
                @endforeach
            </nav>
            <form class="mf-hsearch" action="{{ route('search') }}" method="GET" role="search">
                <label for="header-q" class="sr-only">Search recipes</label>
                {!! $searchIcon !!}
                <input id="header-q" name="q" type="search" maxlength="100" placeholder="Search recipes" autocomplete="off" data-suggest="{{ route('search.suggest') }}" value="{{ request()->routeIs('search') && is_string(request()->query('q')) ? request()->query('q') : '' }}">
            </form>
            <a class="mf-ibtn first" href="{{ route('search') }}" aria-label="Search recipes">{!! $searchIcon !!}</a>
            <button class="mf-ibtn" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="mf-menu" data-toggle="mf-menu">
                <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            </button>
        </div>
    </header>

    <div class="mf-mnav" id="mf-menu" data-open="false" role="dialog" aria-modal="true" aria-label="Menu">
        <div class="top">
            <a href="{{ route('home') }}" class="mf-logo" aria-label="{{ config('app.name') }} home">Mac<span>Food</span></a>
            <button class="mf-ibtn" type="button" aria-label="Close menu" data-close="mf-menu">
                <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <form class="mf-searchbar" action="{{ route('search') }}" method="GET" role="search">
            <label for="menu-q" class="sr-only">Search recipes</label>
            {!! $searchIcon !!}
            <input id="menu-q" name="q" type="search" maxlength="100" placeholder="Search recipes" autocomplete="off" data-suggest="{{ route('search.suggest') }}">
        </form>
        {{-- One landmark for the whole menu (the header and footer navigation are inert while it is open). --}}
        <nav aria-label="Menu">
            @foreach ($nav as $item)
                <a class="l" href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }} <span class="mf-muted" aria-hidden="true">→</span></a>
            @endforeach
            <div class="mf-mnav-more">
                <div>
                    <p class="mf-mnav-h" id="mf-menu-explore">Explore</p>
                    <ul aria-labelledby="mf-menu-explore">@foreach ($explore as $item)<li><a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a></li>@endforeach</ul>
                </div>
                <div>
                    <p class="mf-mnav-h" id="mf-menu-legal">About &amp; legal</p>
                    <ul aria-labelledby="mf-menu-legal">@foreach ($legal as $item)<li><a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a></li>@endforeach</ul>
                </div>
            </div>
        </nav>
    </div>

    <main id="main">
        @yield('content')
    </main>

    <footer class="mf-footer">
        <div class="mf-wrap cols">
            <div>
                <a href="{{ route('home') }}" class="mf-logo">Mac<span>Food</span></a>
                <p>Historical recipes transcribed from old cookbooks, with the source shown on every recipe.</p>
            </div>
            <nav aria-label="Explore">
                <h2>Explore</h2>
                <ul>@foreach ($explore as $item)<li><a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a></li>@endforeach</ul>
            </nav>
            <nav aria-label="Legal">
                <h2>About &amp; legal</h2>
                <ul>@foreach ($legal as $item)<li><a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a></li>@endforeach</ul>
            </nav>
        </div>
        <div class="mf-wrap legal">&copy; {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</div>
    </footer>
</body>
</html>
