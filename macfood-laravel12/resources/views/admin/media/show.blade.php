@extends('layouts.admin')
@section('title', 'Image #'.$asset->id)
@section('content')
    <p><a href="{{ route('admin.media.index') }}">&larr; Images</a></p>
    <h1>Image #{{ $asset->id }}</h1>
    <div class="grid">
        <div class="box"><b>Record</b><br>Origin: {{ $asset->origin }}<br>Source type: {{ $asset->source_type }}<br>
            @if ($asset->external_url) External reference (not displayed, not hotlinked):<br><small>{{ $asset->external_url }}</small><br>@endif
            Local file: {{ $asset->storage_path ?? 'none' }}<br>Displayable now: {{ $asset->isDisplayable() ? 'yes' : 'no' }}<br>
            Linked to: @foreach ($asset->attachments as $l){{ $l->attachable_type }} #{{ $l->attachable_id }} ({{ $l->role }}) @endforeach
        </div>
        <form class="box" method="post" action="{{ route('admin.media.update', $asset) }}">@csrf @method('put')
            <b>Licence and permission</b>
            <p><label>Credit<br><input name="credit" value="{{ old('credit', $asset->credit) }}" style="width:100%"></label></p>
            <p><label>Licence<br><input name="license" value="{{ old('license', $asset->license) }}"></label></p>
            <p><label>Licence URL<br><input name="license_url" value="{{ old('license_url', $asset->license_url) }}" style="width:100%"></label></p>
            <p><label>Permission<br><select name="permission_status">@foreach (\App\Models\MediaAsset::PERMISSIONS as $p)<option @selected($asset->permission_status === $p)>{{ $p }}</option>@endforeach</select></label></p>
            <p><label>Evidence (required for "granted")<br><textarea name="permission_evidence" rows="3">{{ old('permission_evidence', $asset->permission_evidence) }}</textarea></label></p>
            <button>Save</button>
        </form>
    </div>
    <h2>ALT texts (SEO Alt AI)</h2>
    <table tabindex="0"><tr><th>#</th><th>Text</th><th>Status</th><th>Origin</th><th>Issues</th><th></th></tr>
        @forelse ($asset->altTexts as $alt)
            <tr><td>{{ $alt->id }}</td><td>{{ $alt->alt_text }}</td><td>{{ $alt->status }}</td><td>{{ $alt->origin }} {{ $alt->provider }}</td><td>{{ implode(', ', (array) $alt->issues) ?: '—' }}</td>
                <td>@if ($alt->status === 'proposed')<form method="post" action="{{ route('admin.alt.decide', $alt) }}">@csrf<button name="decision" value="approve">Approve</button><button name="decision" value="reject">Reject</button></form>@endif</td></tr>
        @empty <tr><td colspan="6">No ALT text yet.</td></tr> @endforelse
    </table>
    <form class="box" method="post" action="{{ route('admin.media.alt.store', $asset) }}">@csrf
        <p><label>Write an ALT text by hand (describe only what is visible; it stays a proposal until approved)<br><input name="alt_text" maxlength="250" style="width:100%"></label></p>
        <button>Save proposal</button>
    </form>
@endsection
