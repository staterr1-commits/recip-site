{{-- Internal admin layout, in the same MacFood design system as the public
     site (shared tokens, resources/css/tokens.css). Always noindex. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#11130e">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('title', 'Admin') · MacFood admin</title>
    @vite('resources/css/admin.css')
</head>
<body>
<a class="mf-skip" href="#main">Skip to main content</a>
<header>
    <a class="logo" href="{{ route('admin.dashboard') }}">Mac<span>Food</span><small>Admin</small></a>
    @auth
        <nav aria-label="Admin">
            @foreach ([['Overview', 'admin.dashboard', 'admin.dashboard'], ['Catalog', 'admin.catalog.index', 'admin.catalog.*'], ['Images &amp; ALT', 'admin.media.index', 'admin.media.*'], ['Themes', 'admin.themes.index', 'admin.themes.*'], ['SEO', 'admin.seo.index', 'admin.seo.*'], ['Messages', 'admin.messages.index', 'admin.messages.*']] as [$label, $route, $active])
                <a href="{{ route($route) }}" @if (request()->routeIs($active)) aria-current="page" @endif>{!! $label !!}</a>
            @endforeach
            <a href="{{ route('home') }}">View site</a>
        </nav>
        <form method="post" action="{{ route('admin.logout') }}">@csrf<button>Sign out</button></form>
    @endauth
</header>
<main id="main">
    @if (session('status'))<div class="flash" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="err" role="alert">{{ implode(' ', $errors->all()) }}</div>@endif
    @yield('content')
</main>
</body>
</html>
