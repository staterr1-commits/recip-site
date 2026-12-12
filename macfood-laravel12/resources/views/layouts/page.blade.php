@extends('layouts.app')

@section('content')
    <div class="max-w-3xl mx-auto px-4 py-10">
        <h1 class="text-3xl font-bold text-stone-900">@yield('heading')</h1>
        @hasSection('updated')
            <p class="mt-2 text-sm text-stone-500">Last updated: @yield('updated')</p>
        @endif
        <div class="mt-8 space-y-4 leading-relaxed text-stone-700 [&_h2]:mt-10 [&_h2]:text-xl [&_h2]:font-bold [&_h2]:text-stone-900 [&_h3]:mt-6 [&_h3]:font-semibold [&_h3]:text-stone-900 [&_ul]:list-disc [&_ul]:pl-6 [&_ul]:space-y-1 [&_a]:text-orange-700 [&_a]:underline">
            @yield('body')
        </div>
    </div>
@endsection
