@props(['recipe', 'seed', 'label'])
{{-- A recipe image only when its rights are cleared and it has an approved ALT text
     (App\Support\Media\RecipeImage); otherwise the neutral placeholder. --}}
@php $image = \App\Support\Media\RecipeImage::for($recipe); @endphp
@if ($image)
    <figure {{ $attributes->only('class') }}>
        <img src="{{ $image->url }}" alt="{{ $image->alt }}" @if ($image->asset->width) width="{{ $image->asset->width }}" height="{{ $image->asset->height }}" @endif
             loading="lazy" decoding="async" class="mf-photo">
        @if ($image->asset->credit || $image->asset->license)
            <figcaption class="mf-figcap">{{ $image->asset->credit }}@if ($image->asset->credit && $image->asset->license) · @endif{{ $image->asset->license }}</figcaption>
        @endif
    </figure>
@else
    <x-recipe-placeholder :seed="$seed" :label="$label" {{ $attributes }} />
@endif
