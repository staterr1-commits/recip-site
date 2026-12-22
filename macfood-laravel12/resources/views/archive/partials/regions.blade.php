{{-- Cuisines grouped by region. Counts are of published recipes only.
     $level: heading level of the region names (3 under a section h2, 2 right under the h1). --}}
@php $h = 'h'.(int) ($level ?? 3); @endphp
<div class="mf-regions">
    @php $map = $regions; @endphp
    @foreach (['Europe — West', 'Europe — North', 'Europe — Centre & East', 'Americas'] as $i => $main)
        <div class="mf-region">
            @foreach (array_filter([$main, $i === 1 ? 'Asia & Pacific' : null]) as $region)
                @if (isset($map[$region]))
                    <{{ $h }} class="mf-region-h">{{ $region }}</{{ $h }}>
                    @foreach ($map[$region] as $c)
                        <a href="{{ $c->url }}">{{ $c->label }}@if ($c->count > 0)<small>{{ number_format($c->count) }}</small>@endif</a>
                    @endforeach
                @endif
            @endforeach
        </div>
    @endforeach
</div>
