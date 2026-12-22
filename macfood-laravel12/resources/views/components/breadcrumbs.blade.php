@props(['items', 'schema' => true, 'back' => null])
{{-- Visible breadcrumb and its BreadcrumbList JSON-LD, from the same items:
     [[label, url], ..., [current page label]]. schema=false (admin preview,
     records without structured-data permission) renders the links only.
     back: optional [label, url] from App\Support\Navigation\BackLink (the
     listing the visitor came from, with its filters and page).
     On phones the trail folds into one link (NHS pattern): the back link if
     there is one, otherwise the parent section. --}}
@php
    $parent = count($items) > 1 ? $items[count($items) - 2] : null;
    $up = $back ?? ($parent && isset($parent[1]) ? ['Back to '.$parent[0], $parent[1]] : null);
@endphp
@if ($back)
    <a class="mf-back" href="{{ $back[1] }}" data-back>
        <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>{{ $back[0] }}
    </a>
@elseif ($up)
    <a class="mf-back mf-back-phone" href="{{ $up[1] }}">
        <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>{{ $up[0] }}
    </a>
@endif
<nav class="mf-crumbs" aria-label="Breadcrumb">
    @foreach ($items as $item)
        @if ($loop->last)
            <span aria-current="page">{{ $item[0] }}</span>
        @else
            <a href="{{ $item[1] }}">{{ $item[0] }}</a> /
        @endif
    @endforeach
</nav>
@if ($schema)
    @push('head')
        <script type="application/ld+json">{!! \App\Support\Seo\StructuredData::encode(\App\Support\Seo\StructuredData::breadcrumbs($items, url()->current())) !!}</script>
    @endpush
@endif
