@extends('layouts.app')

@section('content')
    <div class="mf-narrow">
        <x-breadcrumbs :items="[['Home', route('home')], [\Illuminate\Support\Facades\View::yieldContent('heading')]]" />
        <h1 class="mf-h1">@yield('heading')</h1>
        @hasSection('updated')
            <p class="mf-muted" style="font-size:14px">Last updated: @yield('updated')</p>
        @endif
        <div class="mf-prose" style="margin-top:26px">
            @yield('body')
        </div>
    </div>
@endsection
