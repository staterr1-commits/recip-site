@extends('layouts.admin')
@section('title', $recipe->displayTitle())
@section('content')
    @php $claims = \App\Support\Catalog\ArchiveClaims::for($recipe); $shown = $recipe->attribution()->sourceBlock(); @endphp
    <p><a href="{{ route('admin.catalog.index') }}">&larr; Catalog</a> · <a href="{{ route('admin.catalog.preview', $recipe) }}">Preview in the site design</a></p>
    <h1>{{ $recipe->displayTitle() }}</h1>
    <div class="grid">
        <div class="box"><b>Provenance</b><br>
            Collection: {{ $recipe->collection }} ({{ $recipe->collection_name }})<br>
            Cuisine: {{ $recipe->cultureLabel() ?? '—' }}<br>
            <i>Archive claims (unverified, never shown publicly):</i><br>
            Book: {{ $claims->book }}<br>
            Author: {{ $claims->author ?? '—' }}<br>
            Year: {{ $claims->year }}<br>
            Scan: <a href="{{ $claims->scanUrl }}" rel="noopener noreferrer">{{ $claims->scanUrl }}</a><br>
            <i>Public attribution (AttributionPresenter):</i> {{ $shown['title'] ?? 'no reviewed source' }}@if ($shown['author']) · {{ $shown['author'] }}@endif @if ($shown['year']) · {{ $shown['year'] }}@endif<br>
            Archive file: {{ $recipe->md_path }} (line {{ $recipe->jsonl_line }})<br>
            Record SHA-256: <small>{{ $recipe->record_sha256 }}</small><br>
            Import batch: #{{ $recipe->batch_id }} {{ $recipe->batch?->selection_version }}
        </div>
        <div class="box"><b>Rights (audit, not a decision)</b><br>
            Group {{ $recipe->rights_group }}<br>US: {{ $claims->basisUs }}<br>EU: {{ $claims->basisEu }}<br>
            Text layer: {{ $recipe->text_layer }}<br>Licence claimed by archive: {{ $claims->license }}<br>
            Content policy: {{ $recipe->content_policy }}
        </div>
        <div class="box"><b>Workflow</b><br>
            Status: {{ $recipe->status }}<br>Needs review: {{ $recipe->needs_review ? 'yes' : 'no' }}<br>
            Integrity: {{ $recipe->integrity_status }}<br>Excluded: {{ $recipe->exclusion_reason ?? 'no' }}<br>
            Quality flags: {{ implode(', ', (array) $recipe->quality_flags) ?: '—' }}<br>
            Duplicate of: @if ($recipe->duplicateOf)<a href="{{ route('admin.catalog.show', $recipe->duplicateOf) }}">#{{ $recipe->duplicateOf->id }} {{ $recipe->duplicateOf->title }}</a>@else — @endif<br>
            Twins: @forelse ($twins as $t)<a href="{{ route('admin.catalog.show', $t) }}">#{{ $t->id }}</a> @empty — @endforelse
        </div>
        <div class="box"><b>Publication gate</b>
            @foreach ($gate as $scope => $result)<br>{{ $scope }}: {{ $result->allowed ? 'allowed' : 'refused' }} @unless($result->allowed)<small>({{ implode(', ', $result->reasons) }})</small>@endunless @endforeach
        </div>
    </div>

    @php $seo = \App\Seo\Content\RecordSeoPanel::for($recipe); @endphp
    <h2>Search (SEO)</h2>
    <div class="box">
        <b>In search results</b><br>
        Title ({{ $seo['title_length'] }} characters): {{ $seo['title'] }}<br>
        Description ({{ $seo['description_length'] }}): {{ $seo['description'] }}<br>
        Address: {{ $seo['url'] }}<br>
        Structured data: {{ $seo['markup'] }}<br>
        Linked from: @if ($seo['cuisine_hub'])<a href="{{ $seo['cuisine_hub'] }}">cuisine page</a> · @endif <a href="{{ $seo['collection_hub'] }}">collection page</a><br>
        Search intent the title answers: {{ $seo['intent'] }}<br>
        <b>Last audit</b> @if ($seo['audit_run'])(run #{{ $seo['audit_run'] }}) @endif
        @forelse ($seo['issues'] as $i)<br>· {{ $i->severity }} {{ $i->check_code }}: {{ $i->description }} <i>{{ $i->recommendation }}</i>
        @empty<br>No findings for this record. @endforelse
    </div>

    <h2>Original text (verbatim, never edited)</h2>
    @if ($recipe->isMetadataOnly())
        <p>Metadata only: the text of this source is not stored (rights group {{ $recipe->rights_group }}).</p>
    @else
        <pre>{{ $recipe->body_markdown }}</pre>
    @endif

    <h2>Editions</h2>
    <table tabindex="0"><tr><th>v</th><th>Title</th><th>Status</th><th>Based on</th><th></th></tr>
        @forelse ($recipe->editions as $e)
            <tr><td>{{ $e->version }}</td><td>{{ $e->title }}<br><small>{{ count($e->ingredients) }} ingredients, {{ count($e->directions) }} steps</small></td><td>{{ $e->status }}</td>
                <td><small>{{ $e->based_on_sha256 === $recipe->record_sha256 ? 'current original' : 'older original' }}</small></td>
                <td>@if ($e->status === 'draft')
                    <form method="post" action="{{ route('admin.editions.decide', $e) }}" style="display:inline">@csrf<button name="decision" value="approved">Approve</button><button name="decision" value="rejected">Reject</button></form>
                @endif</td></tr>
        @empty <tr><td colspan="5">No editions yet.</td></tr> @endforelse
    </table>
    @unless ($recipe->isMetadataOnly())
        <details class="box"><summary>New edition (the original stays unchanged)</summary>
            <form method="post" action="{{ route('admin.catalog.editions.store', $recipe) }}">@csrf
                <p><label>Title<br><input name="title" value="{{ old('title', $recipe->editions->first()?->title ?? $recipe->displayTitle()) }}" style="width:100%"></label></p>
                <p><label>Ingredients (one per line)<br><textarea name="ingredients" rows="8">{{ old('ingredients', implode("\n", $recipe->editions->first()?->ingredients ?? $recipe->ingredientLines())) }}</textarea></label></p>
                <p><label>Directions (one step per line)<br><textarea name="directions" rows="10">{{ old('directions', implode("\n", $recipe->editions->first()?->directions ?? $recipe->directionSteps())) }}</textarea></label></p>
                <p><label>Editor notes<br><textarea name="editor_notes" rows="3">{{ old('editor_notes') }}</textarea></label></p>
                <button>Save edition as draft</button>
            </form>
        </details>
    @endunless

    <h2>Images</h2>
    @forelse ($recipe->mediaAttachments as $m)
        <p><a href="{{ route('admin.media.show', $m->asset) }}">Image #{{ $m->asset->id }}</a> ({{ $m->role }}, permission {{ $m->asset->permission_status }})</p>
    @empty <p>No image. The site shows the placeholder; no image is ever substituted.</p> @endforelse

    <h2>Same book</h2>
    <p>@foreach ($related as $r)<a href="{{ route('admin.catalog.show', $r) }}">{{ $r->title }}</a> · @endforeach</p>
@endsection
