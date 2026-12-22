@extends('layouts.app')

@section('title', 'Page not found')
@section('description', 'The page you are looking for does not exist or is not available.')
@section('robots', 'noindex,follow')
{{-- Never echo the requested address (it may name a draft): canonical is the home page. --}}
@section('canonical', route('home'))

@section('content')
    <div class="mf-narrow" style="text-align:center;padding-top:40px">
        <p class="mf-kicker">404</p>
        <h1 class="mf-h1">Page not found</h1>
        <p class="mf-lead" style="margin-inline:auto">The page you are looking for does not exist or is not available.</p>
        <p style="margin-top:28px;display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
            <a href="{{ route('home') }}" class="mf-btn">Go to the home page</a>
            <a href="{{ route('search') }}" class="mf-btn mf-btn-ghost">Search recipes</a>
        </p>
    </div>
@endsection
