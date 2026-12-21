@props(['recipe'])
@php
    // A recipe whose stored slug gives no URL (e.g. empty) is shown without a link.
    $url = $recipe->pageUrl();
    $tag = $url !== null ? 'a' : 'div';
@endphp
<article class="group bg-white rounded-xl overflow-hidden border border-stone-200 shadow-sm hover:shadow-md transition">
    <{{ $tag }} @if ($url !== null) href="{{ $url }}" @endif class="block focus:outline-none focus-visible:ring-2 focus-visible:ring-orange-500">
        <x-recipe-placeholder :seed="$recipe->category?->slug ?? $recipe->slug" :label="$recipe->title" class="aspect-[16/10]" />
        <div class="p-4">
            <div class="flex flex-wrap gap-2 text-xs font-semibold">
                @if ($recipe->category)
                    <span class="rounded bg-orange-50 px-2 py-0.5 text-orange-700">{{ $recipe->category->name }}</span>
                @endif
                @if ($recipe->cuisine)
                    <span class="rounded bg-stone-100 px-2 py-0.5 text-stone-600">{{ $recipe->cuisine->name }}</span>
                @endif
            </div>
            <h3 class="mt-2 font-semibold leading-snug text-stone-900 group-hover:text-orange-700">{{ $recipe->title }}</h3>
        </div>
    </{{ $tag }}>
</article>
