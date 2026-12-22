@extends('layouts.admin')
@section('title', 'Images & ALT')
@section('content')
    <h1>Images <small>({{ $assets->total() }})</small></h1>
    <p>Filter: <a href="{{ route('admin.media.index') }}">all</a>@foreach (\App\Models\MediaAsset::PERMISSIONS as $p) · <a href="{{ route('admin.media.index', ['permission' => $p]) }}">{{ $p }}</a>@endforeach</p>
    <p>An image is shown on the site only with a local file, a licence or credit, and permission "granted". External references are never hotlinked.</p>
    <table tabindex="0"><tr><th>#</th><th>Origin</th><th>Source</th><th>Permission</th><th>Licence / credit</th><th>Linked</th></tr>
        @foreach ($assets as $a)
            <tr><td><a href="{{ route('admin.media.show', $a) }}">{{ $a->id }}</a></td><td>{{ $a->origin }}</td><td>{{ $a->source_type }}</td><td>{{ $a->permission_status }}</td><td>{{ $a->license ?? '—' }} / {{ $a->credit ?? '—' }}</td><td>{{ $a->attachments_count }}</td></tr>
        @endforeach
    </table>
    {{ $assets->links() }}
    <h2>ALT proposals waiting for review ({{ $pendingAlts->count() }})</h2>
    <table tabindex="0"><tr><th>ALT</th><th>Image</th><th>Origin</th><th>Issues</th><th></th></tr>
        @forelse ($pendingAlts as $alt)
            <tr><td>{{ $alt->alt_text }}</td><td><a href="{{ route('admin.media.show', $alt->media_asset_id) }}">#{{ $alt->media_asset_id }}</a></td><td>{{ $alt->origin }} {{ $alt->provider }}</td><td>{{ implode(', ', (array) $alt->issues) ?: '—' }}</td>
                <td><form method="post" action="{{ route('admin.alt.decide', $alt) }}">@csrf<button name="decision" value="approve">Approve</button><button name="decision" value="reject">Reject</button></form></td></tr>
        @empty <tr><td colspan="5">None.</td></tr> @endforelse
    </table>
@endsection
