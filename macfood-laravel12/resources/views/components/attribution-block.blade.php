@props(['attribution'])
@php($source = $attribution->sourceBlock())
{{-- Bibliography of the edition the recipe was taken from. Only facts the
     presenter allows: a year only when the edition year is verified, an author
     only from the catalogue or title page (an attribution is labelled as such). --}}
<section aria-labelledby="source-heading" {{ $attributes->merge(['class' => 'rounded-xl border border-stone-200 bg-white p-5']) }}>
    <h2 id="source-heading" class="text-lg font-bold text-stone-900">Source</h2>
    @if ($source['title'])
        <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
            <dt class="font-semibold text-stone-500">Book</dt>
            <dd class="text-stone-900"><cite class="not-italic">{{ $source['title'] }}</cite>@if ($source['title_full'])<span class="block text-stone-500">{{ $source['title_full'] }}</span>@endif</dd>
            @if ($source['author'])
                <dt class="font-semibold text-stone-500">Author</dt>
                <dd class="text-stone-900">{{ ucfirst($source['author']) }}</dd>
            @endif
            @if ($source['edition'])
                <dt class="font-semibold text-stone-500">Edition</dt>
                <dd class="text-stone-900">{{ $source['edition'] }}</dd>
            @endif
            @if ($source['publisher'])
                <dt class="font-semibold text-stone-500">Publisher</dt>
                <dd class="text-stone-900">{{ $source['publisher'] }}</dd>
            @endif
            @if ($source['year'])
                <dt class="font-semibold text-stone-500">Edition year</dt>
                <dd class="text-stone-900">{{ $source['year'] }}</dd>
            @endif
            @if ($source['link'])
                <dt class="font-semibold text-stone-500">Source copy</dt>
                <dd><a href="{{ $source['link'] }}" rel="noopener" class="font-medium text-orange-700 underline hover:text-orange-800">{{ $source['link_label'] }}</a></dd>
            @endif
        </dl>
        @if ($source['year_note'])
            <p class="mt-3 text-sm text-stone-500">{{ $source['year_note'] }}</p>
        @endif
        @if ($source['transcription'])
            <p class="mt-4 border-t border-stone-200 pt-4 text-sm leading-relaxed text-stone-600">
                The recipe title is kept as in the book. Text layer: {{ $source['transcription'] }}.
            </p>
        @endif
    @else
        <p class="mt-3 text-sm text-stone-500">The source of this recipe has not been recorded yet.</p>
    @endif
</section>
