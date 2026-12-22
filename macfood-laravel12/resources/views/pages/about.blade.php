@extends('layouts.page')

@section('title', 'About')
@section('description', 'About '.config('app.name').': our mission, how we source historical recipes and our editorial policy.')
@section('heading', 'About '.config('app.name'))

@section('body')
    @php $site = config('app.name'); @endphp

    <p>{{ $site }} is a free recipe website for home cooks. Our goal is simple: clear ingredient lists and step-by-step instructions, without long stories before the recipe, so you can find a dish and start cooking.</p>

    <h2>What you will find here</h2>
    <ul>
        <li>Recipes organised by <a href="{{ route('categories.index') }}">category</a> and <a href="{{ route('cuisines.index') }}">cuisine</a>.</li>
        <li>Search by dish name or ingredient.</li>
        <li>Clean recipe pages that work well on phones, tablets and in print.</li>
    </ul>

    <h2>Editorial policy</h2>
    <h3>Sources and credit</h3>
    <p>We record where each recipe comes from and credit the source on the recipe page. Our collection includes transcriptions of historical cookbooks from open digital archives. We are reviewing the origin of every recipe in the collection, and recipes are published for search engines only after their source, content and rights have been checked.</p>

    <h3>Accuracy and corrections</h3>
    <p>We aim to keep ingredients and instructions accurate and easy to follow. If you spot a mistake, a missing step or an unclear instruction, please <a href="{{ route('contact') }}">tell us</a> — we review every report and correct errors as quickly as we can.</p>

    <h3>Independence and advertising</h3>
    <p>The Site does not currently show advertisements. Google AdSense is not enabled. If we decide to introduce advertising in the future, we will first update our <a href="{{ route('terms') }}">Terms of Use</a> and <a href="{{ route('privacy') }}">Privacy Policy</a> and inform users on the Site before any advertising is enabled. Any advertising would be clearly separated from recipe content, and advertisers would have no influence over which recipes we publish or how we describe them. We do not publish paid or sponsored recipes without labelling them clearly.</p>

    <h3>Health and safety</h3>
    <p>Recipes are for general information and are not medical or nutritional advice. Please check ingredients for allergens and follow safe food-handling practices.</p>

    <h2>Contact</h2>
    <p>Questions, suggestions or rights concerns? Visit our <a href="{{ route('contact') }}">contact page</a>.</p>
@endsection
