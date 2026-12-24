@extends('layouts.admin')
@section('title', 'SEO findings')
@section('content')
    <h1>SEO findings @if ($code)<small>· {{ $code }}</small>@endif</h1>
    <p>Run #{{ $run->id }} · {{ number_format($issues->total()) }} findings · <a href="{{ route('admin.seo.index') }}">Back to SEO</a></p>
    <table tabindex="0">
        <thead><tr><th>Severity</th><th>Check</th><th>Subject</th><th>Finding</th><th>What to do</th></tr></thead>
        <tbody>
            @forelse ($issues as $i)
                @php $url = $i->details['url'] ?? (str_starts_with($i->subject_key, 'http') ? $i->subject_key : null); @endphp
                <tr>
                    <td>{{ $i->severity }}</td><td>{{ $i->check_code }}</td>
                    <td>
                        @if (preg_match('/^archive_recipe:(\d+)$/', $i->subject_key, $m))<a href="{{ route('admin.catalog.show', (int) $m[1]) }}">{{ $i->subject_key }}</a>
                        @elseif ($url)<a href="{{ $url }}">{{ \Illuminate\Support\Str::limit($url, 80) }}</a>
                        @else {{ $i->subject_key }} @endif
                    </td>
                    <td>{{ $i->description }}</td><td>{{ $i->recommendation }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No findings.</td></tr>
            @endforelse
        </tbody>
    </table>
    {{ $issues->links() }}
@endsection
