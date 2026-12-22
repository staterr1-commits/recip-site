@extends('layouts.admin')
@section('title', 'Catalog')
@php $v = $filters->values; $labels = config('archive_catalog.cultures'); @endphp
@section('content')
    <h1>Catalog <small>({{ number_format($recipes->total()) }} records)</small></h1>
    <form class="filters" method="get">
        <input type="search" name="q" aria-label="Search title or text" value="{{ $v['q'] ?? '' }}" placeholder="Search title or text">
        <select name="culture" aria-label="Cuisine"><option value="">All cuisines</option>@foreach ($cultures as $c => $n)<option value="{{ $c }}" @selected(($v['culture'] ?? '') === $c)>{{ $labels[$c] ?? $c }} ({{ $n }})</option>@endforeach</select>
        <select name="collection" aria-label="Collection"><option value="">All collections</option>@foreach ($collections as $c => $n)<option value="{{ $c }}" @selected(($v['collection'] ?? '') === $c)>{{ $c }} ({{ $n }})</option>@endforeach</select>
        <select name="source" aria-label="Source book"><option value="">All sources</option>@foreach ($sources as $s => $n)<option value="{{ $s }}" @selected(($v['source'] ?? '') === $s)>{{ \Illuminate\Support\Str::limit($s, 50) }} ({{ $n }})</option>@endforeach</select>
        <input name="decade" aria-label="Decade" value="{{ $v['decade'] ?? '' }}" placeholder="Decade, e.g. 1880" size="10">
        <select name="group" aria-label="Rights group"><option value="">Any rights group</option>@foreach ([1, 2, 3] as $g)<option value="{{ $g }}" @selected(($v['group'] ?? '') === (string) $g)>group {{ $g }}</option>@endforeach</select>
        <select name="excluded" aria-label="Excluded"><option value="">Excluded or not</option><option value="none" @selected(($v['excluded'] ?? '') === 'none')>not excluded</option><option value="any" @selected(($v['excluded'] ?? '') === 'any')>excluded</option></select>
        <select name="review" aria-label="Review state"><option value="">Review: any</option><option value="yes" @selected(($v['review'] ?? '') === 'yes')>needs review</option><option value="no" @selected(($v['review'] ?? '') === 'no')>reviewed</option></select>
        <select name="sort" aria-label="Sort">@foreach (array_keys(\App\Support\Catalog\CatalogFilters::SORTS) as $s)<option value="{{ $s }}" @selected(($v['sort'] ?? 'title') === $s)>sort: {{ $s }}</option>@endforeach</select>
        <button>Apply</button> <a href="{{ route('admin.catalog.index') }}">Reset</a>
    </form>
    <table tabindex="0">
        <tr><th>#</th><th>Title (original)</th><th>Cuisine / collection</th><th>Book (archive claim)</th><th>Year (claim)</th><th>State</th></tr>
        @foreach ($recipes as $r)
            <tr>
                <td>{{ $r->id }}</td>
                <td><a href="{{ route('admin.catalog.show', $r) }}">{{ $r->displayTitle() }}</a></td>
                <td>{{ $r->cultureLabel() }}<br><small>{{ $r->collection }}</small></td>
                @php $claims = \App\Support\Catalog\ArchiveClaims::for($r); @endphp
                <td>{{ \Illuminate\Support\Str::limit($claims->book, 60) }}</td>
                <td>{{ $claims->year }}</td>
                <td>
                    <span class="tag">{{ $r->status }}</span><span class="tag">group {{ $r->rights_group }}</span>
                    @if ($r->content_policy !== 'full_text')<span class="tag">{{ $r->content_policy }}</span>@endif
                    @if ($r->exclusion_reason)<span class="tag">excluded: {{ $r->exclusion_reason }}</span>@endif
                    @if ($r->needs_review)<span class="tag">review</span>@endif
                </td>
            </tr>
        @endforeach
    </table>
    {{ $recipes->links() }}
@endsection
