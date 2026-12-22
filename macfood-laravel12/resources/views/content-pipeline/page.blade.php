@extends('layouts.app')
{{-- E8: the page a pipeline draft would become, for the editor only. Never
     served by a route; written to storage as a file. noindex, and marked
     as a draft in the page itself. --}}
@section('title', $draft->title.' — draft')
@section('description', $draft->metaDescription)
@section('robots', 'noindex,nofollow')

@section('content')
<main id="main" class="mf-wrap">
    <p class="mf-badge" role="note">Draft · not published · awaiting editorial approval</p>
    <article>
        <h1 class="mf-h1">{{ $draft->title }}</h1>
        <p class="mf-lede">{{ $draft->intro }}</p>

        <section aria-labelledby="ing-h">
            <h2 id="ing-h">Ingredients</h2>
            <ul>@foreach ($draft->ingredients as $line)<li>{{ $line }}</li>@endforeach</ul>
        </section>

        <section aria-labelledby="steps-h">
            <h2 id="steps-h">Method</h2>
            <ol>@foreach ($draft->steps as $line)<li>{{ $line }}</li>@endforeach</ol>
        </section>

        <section aria-labelledby="src-h">
            <h2 id="src-h">Source</h2>
            @if ($source['title'])
                <p>{{ $source['title'] }}@if ($source['author']), {{ $source['author'] }}@endif @if ($source['year'])({{ $source['year'] }})@endif.</p>
            @else
                <p>The source edition has not been confirmed yet; the page cannot be approved until it is.</p>
            @endif
            @if ($source['link'])<p><a href="{{ $source['link'] }}" rel="nofollow noopener">{{ $source['link_label'] }}</a></p>@endif
            <h3>Original text, unchanged</h3>
            <ul>@foreach ($recipe->ingredientLines() as $line)<li>{{ $line }}</li>@endforeach</ul>
            <ol>@foreach ($recipe->directionSteps() as $line)<li>{{ $line }}</li>@endforeach</ol>
        </section>
    </article>
</main>
@endsection
