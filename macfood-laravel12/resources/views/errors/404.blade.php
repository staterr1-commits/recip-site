@extends('layouts.app')

@section('title', 'Page not found')
@section('description', 'The page you are looking for does not exist or is not available.')
@section('robots', 'noindex,follow')
{{-- Never echo the requested address (it may name a draft): canonical is the home page. --}}
@section('canonical', route('home'))

@section('content')
    <div class="max-w-3xl mx-auto px-4 py-16 text-center">
        <p class="text-sm font-semibold text-orange-700">404</p>
        <h1 class="mt-2 text-3xl font-bold text-stone-900">Page not found</h1>
        <p class="mt-4 text-stone-600">The page you are looking for does not exist or is not available.</p>
        <p class="mt-8">
            <a href="{{ route('home') }}" class="inline-block rounded-md bg-orange-600 px-4 py-2 font-medium text-white hover:bg-orange-700">Go to the home page</a>
            <a href="{{ route('search') }}" class="ml-2 inline-block rounded-md px-4 py-2 font-medium text-orange-700 hover:bg-orange-50">Search recipes</a>
        </p>
    </div>
@endsection
