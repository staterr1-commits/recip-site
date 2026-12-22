@props(['recipe'])
@php
    // A recipe whose stored slug gives no URL (e.g. empty) is shown without a link.
    $url = $recipe->pageUrl();
    $tag = $url !== null ? 'a' : 'div';
@endphp
<article class="mf-card">
<{{ $tag }} @if ($url !== null) href="{{ $url }}" @endif class="mf-rc">
    <span class="kick"><span class="mf-tag">{{ $recipe->cuisine?->name ?? 'Modern' }}</span>@if ($recipe->category)<span class="mf-tag" style="color:var(--mf-mute)">{{ $recipe->category->name }}</span>@endif</span>
    <span class="t">{{ $recipe->title }}</span>
    <span class="from">Modern recipe</span>
</{{ $tag }}>
</article>
