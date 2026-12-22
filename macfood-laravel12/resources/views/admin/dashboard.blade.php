@extends('layouts.admin')
@section('title', 'Overview')
@php $labels = config('archive_catalog.cultures'); @endphp
@section('content')
    <h1>Overview</h1>
    <div class="grid">
        <div class="box"><b>Historical records</b><br>{{ number_format($archiveTotal) }}<br>public: {{ $publicArchive }}</div>
        <div class="box"><b>Modern (legacy) recipes</b><br>{{ number_format($legacyTotal) }}<br>public: {{ $publicLegacy }}</div>
        <div class="box"><b>Needs review</b><br>{{ number_format($needsReview) }}</div>
        <div class="box"><b>Marked duplicates</b><br>{{ number_format($duplicates) }}</div>
    </div>
    <p>Public counts come from the publication gate. Nothing in this admin area publishes.</p>
    <div class="grid">
        <div class="box"><b>Audit rights group</b>@foreach ($byGroup as $g => $n)<br><a href="{{ route('admin.catalog.index', ['group' => $g]) }}">group {{ $g }}</a>: {{ number_format($n) }}@endforeach</div>
        <div class="box"><b>Content policy</b>@foreach ($byPolicy as $p => $n)<br><a href="{{ route('admin.catalog.index', ['policy' => $p]) }}">{{ $p }}</a>: {{ number_format($n) }}@endforeach</div>
        <div class="box"><b>Excluded</b>@forelse ($byExclusion as $r => $n)<br><a href="{{ route('admin.catalog.index', ['excluded' => $r]) }}">{{ $r }}</a>: {{ $n }}@empty<br>none @endforelse</div>
        <div class="box"><b>Editions</b>@forelse ($editions as $s => $n)<br>{{ $s }}: {{ $n }}@empty<br>none @endforelse</div>
        <div class="box"><b>Images</b>@forelse ($media as $s => $n)<br><a href="{{ route('admin.media.index', ['permission' => $s]) }}">{{ $s }}</a>: {{ $n }}@empty<br>none @endforelse</div>
        <div class="box"><b>ALT texts</b>@forelse ($alts as $s => $n)<br>{{ $s }}: {{ $n }}@empty<br>none @endforelse</div>
    </div>
    <h2>Cuisines (cultures)</h2>
    <table tabindex="0"><tr><th>Culture</th><th>Records</th></tr>
        @foreach ($byCulture as $c => $n)<tr><td><a href="{{ route('admin.catalog.index', ['culture' => $c]) }}">{{ $labels[$c] ?? $c }}</a></td><td>{{ number_format($n) }}</td></tr>@endforeach
    </table>
@endsection
