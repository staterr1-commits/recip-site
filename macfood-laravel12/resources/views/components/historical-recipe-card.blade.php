@props(['recipe'])
@php
    // Everything about the source comes from the presenter: a year only when the
    // edition year is verified, nothing from the legacy source columns.
    $attribution = $recipe->attribution();
    $year = $attribution->editionYearForDisplay();
    $book = $attribution->titleForDisplay();
    // A record whose stored collection or slug gives no URL is shown without a link.
    $url = $recipe->pageUrl();
    $tag = $url !== null ? 'a' : 'div';
@endphp
<article class="group bg-white rounded-xl overflow-hidden border border-stone-200 shadow-sm hover:shadow-md transition">
    <{{ $tag }} @if ($url !== null) href="{{ $url }}" @endif class="block focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-500">
        <x-recipe-placeholder :seed="$recipe->collection" :label="$recipe->displayTitle()" class="aspect-[16/10]" />
        <div class="p-4">
            <div class="flex flex-wrap gap-2 text-xs font-semibold">
                <span class="rounded bg-amber-50 px-2 py-0.5 text-amber-800">Historical{{ $year ? ' · '.$year : '' }}</span>
                <span class="rounded bg-stone-100 px-2 py-0.5 text-stone-600">{{ $recipe->collectionLabel() }}</span>
            </div>
            <h3 class="mt-2 font-semibold leading-snug text-stone-900 group-hover:text-amber-800 break-words">{{ $recipe->displayTitle() }}</h3>
            @if ($book)
                <p class="mt-1 text-sm text-stone-500 break-words">{{ $book }}</p>
            @endif
        </div>
    </{{ $tag }}>
</article>
