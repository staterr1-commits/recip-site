@props(['recipe'])
@php
    // Everything about the source comes from the presenter: a year only when the
    // edition year is verified, nothing from the legacy source columns.
    $attribution = $recipe->attribution();
    $year = $attribution->editionYearForDisplay();
    $book = $attribution->titleForDisplay();
    $culture = $recipe->cultureLabel();
    $original = $recipe->title_original && $recipe->title_original !== $recipe->displayTitle() ? $recipe->title_original : null;
    // A record whose stored collection or slug gives no URL is shown without a link.
    $url = $recipe->pageUrl();
    $tag = $url !== null ? 'a' : 'div';
@endphp
<article class="mf-card">
<{{ $tag }} @if ($url !== null) href="{{ $url }}" @endif class="mf-rc">
    <span class="kick"><span class="mf-tag">{{ $culture ?? 'Historical' }}</span><span class="mf-tag" style="color:var(--mf-mute)">Historical{{ $year ? ' · '.$year : '' }}</span></span>
    <span class="t">{{ $recipe->displayTitle() }}</span>
    @if ($original)<span class="o">{{ $original }}</span>@endif
    <span class="from">{{ $book ?? $recipe->collectionLabel() }}</span>
</{{ $tag }}>
</article>
