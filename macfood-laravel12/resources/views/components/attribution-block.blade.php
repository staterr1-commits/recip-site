@props(['attribution'])
@php($source = $attribution->sourceBlock())
{{-- Bibliography of the edition the recipe was taken from. Only facts the
     presenter allows: a year only when the edition year is verified, an author
     only from the catalogue or title page (an attribution is labelled as such). --}}
<section aria-labelledby="source-heading" {{ $attributes->merge(['class' => 'mf-panel']) }}>
    <h2 id="source-heading">Source</h2>
    @if ($source['title'])
        <dl>
            <dt>Book</dt>
            <dd><cite>{{ $source['title'] }}</cite>@if ($source['title_full'])<br><span class="mf-muted">{{ $source['title_full'] }}</span>@endif</dd>
            @if ($source['author'])
                <dt>Author</dt><dd>{{ ucfirst($source['author']) }}</dd>
            @endif
            @if ($source['edition'])
                <dt>Edition</dt><dd>{{ $source['edition'] }}</dd>
            @endif
            @if ($source['publisher'])
                <dt>Publisher</dt><dd>{{ $source['publisher'] }}</dd>
            @endif
            @if ($source['year'])
                <dt>Edition year</dt><dd>{{ $source['year'] }}</dd>
            @endif
            @if ($source['link'])
                <dt>Source copy</dt><dd><a href="{{ $source['link'] }}" rel="noopener">{{ $source['link_label'] }}</a></dd>
            @endif
        </dl>
        @if ($source['year_note'])
            <p style="margin-top:12px" class="mf-muted">{{ $source['year_note'] }}</p>
        @endif
        @if ($source['transcription'])
            {{-- Internal review codes such as "(category A)" are not for visitors. --}}
            @php($layer = trim((string) preg_replace('/\s*\((?:category|rights group|audit group)[^)]*\)/i', '', $source['transcription'])))
            <p style="margin-top:12px">The recipe title is kept as in the book. Transcription: {{ ['project-gutenberg' => 'Project Gutenberg'][$layer] ?? $layer }}.</p>
        @endif
    @else
        <p>The source of this recipe has not been recorded yet.</p>
    @endif
</section>
