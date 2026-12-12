@props(['seed' => '', 'label' => null])
@php
    // Local, deterministic placeholder (no external images are loaded).
    $palettes = [
        ['#fde68a', '#f59e0b'], ['#fecaca', '#ef4444'], ['#bbf7d0', '#16a34a'],
        ['#bfdbfe', '#2563eb'], ['#ddd6fe', '#7c3aed'], ['#fed7aa', '#ea580c'],
        ['#a5f3fc', '#0891b2'], ['#fbcfe8', '#db2777'],
    ];
    [$bg, $fg] = $palettes[abs(crc32((string) $seed)) % count($palettes)];
    $id = 'ph'.substr(md5($seed.$label.uniqid('', true)), 0, 8);
@endphp
<div {{ $attributes->merge(['class' => 'relative overflow-hidden']) }} style="background-color: {{ $bg }}">
    <svg viewBox="0 0 160 100" preserveAspectRatio="xMidYMid slice" class="absolute inset-0 h-full w-full" role="img" aria-label="{{ $label ? 'Illustration for '.$label : 'Recipe illustration' }}">
        <defs>
            <pattern id="{{ $id }}" width="16" height="16" patternUnits="userSpaceOnUse">
                <circle cx="2" cy="2" r="1.2" fill="{{ $fg }}" opacity="0.18"/>
            </pattern>
        </defs>
        <rect width="160" height="100" fill="url(#{{ $id }})"/>
        <circle cx="80" cy="50" r="27" fill="#ffffff" opacity="0.9"/>
        <circle cx="80" cy="50" r="19" fill="none" stroke="{{ $fg }}" stroke-width="2" opacity="0.5"/>
        <g fill="{{ $fg }}" opacity="0.75">
            <rect x="43" y="28" width="3" height="44" rx="1.5"/>
            <rect x="39" y="28" width="2" height="14" rx="1"/>
            <rect x="48" y="28" width="2" height="14" rx="1"/>
            <path d="M114 28 c6 4 6 18 0 22 v22 h-3 V28 z"/>
        </g>
    </svg>
</div>
