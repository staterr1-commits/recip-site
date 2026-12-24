@extends('layouts.admin')
@section('title', 'SEO')
@section('content')
    <h1>SEO</h1>
    @if (session('status'))<p role="status"><strong>{{ session('status') }}</strong></p>@endif

    <h2>Technical audit</h2>
    @if ($run)
        <p>Run #{{ $run->id }} ({{ $run->algorithm_version }}) finished {{ $run->finished_at?->format('Y-m-d H:i') }} UTC:
            {{ number_format($run->pages_checked) }} pages, {{ number_format($run->records_checked) }} records ·
            <strong>{{ $run->critical_count }}</strong> critical · {{ $run->warning_count }} warnings · {{ $run->info_count }} info · {{ $run->not_verified_count }} not verified.
            <a href="{{ route('admin.seo.issues') }}">All findings</a></p>
        <table tabindex="0">
            <thead><tr><th>Severity</th><th>Group</th><th>Check</th><th>Findings</th></tr></thead>
            <tbody>
                @foreach ($issues as $i)
                    <tr><td>{{ $i->severity }}</td><td>{{ $i->check_group }}</td><td><a href="{{ route('admin.seo.issues', ['code' => $i->check_code]) }}">{{ $i->check_code }}</a></td><td>{{ number_format($i->n) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p>No completed audit yet. Run <code>php artisan seo:audit</code> (it also runs every week from the scheduler when SEO_AI_AUDIT_ENABLED=true).</p>
    @endif

    <h2>Recommendations waiting for a decision</h2>
    <p>
        @foreach (\App\Models\SeoRecommendation::STATUSES as $s){{ $s }}: {{ $recommendationCounts[$s] ?? 0 }}@if (! $loop->last) · @endif @endforeach
        @unless ($intelEnabled) — <strong>SEO intelligence is off (SEO_AI_INTEL_ENABLED): decisions cannot be recorded.</strong>@endunless
    </p>
    <table tabindex="0">
        <thead><tr><th>#</th><th>Priority</th><th>Status</th><th>Problem</th><th>Proposed action</th><th>Decide</th></tr></thead>
        <tbody>
            @forelse ($recommendations as $r)
                <tr>
                    <td>{{ $r->id }}</td><td>{{ $r->priority }}</td><td>{{ $r->status }}</td>
                    <td>{{ \Illuminate\Support\Str::limit($r->problem, 220) }}</td>
                    <td>{{ \Illuminate\Support\Str::limit($r->proposed_action, 220) }}</td>
                    <td>
                        @foreach (\App\Models\SeoRecommendation::TRANSITIONS[$r->status] ?? [] as $to)
                            <form method="POST" action="{{ route('admin.seo.recommendations.transition', $r->id) }}" style="display:inline">@csrf
                                <input type="hidden" name="status" value="{{ $to }}"><button type="submit">{{ $to }}</button></form>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">Nothing waiting. New recommendations come from <code>php artisan seo:intel:analyze</code> after each audit.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Search performance</h2>
    @if ($search['period'])
        <p>Imported data for {{ $search['period']['from'] }} – {{ $search['period']['to'] }}: {{ number_format($search['totals']['queries']) }} queries,
            {{ number_format($search['totals']['clicks']) }} clicks, {{ number_format($search['totals']['impressions']) }} impressions.</p>
        <h3>Striking distance (positions 4–20): strengthen these pages</h3>
        <table tabindex="0"><thead><tr><th>Query</th><th>Impressions</th><th>Position</th><th>Intent</th><th>Page</th></tr></thead><tbody>
            @forelse ($search['striking'] as $s)
                <tr><td>{{ $s['query'] }}</td><td>{{ $s['impressions'] }}</td><td>{{ $s['position'] }}</td><td>{{ $s['intent'] }}</td>
                    <td>@foreach ($s['published_matches'] as $m)<a href="{{ $m['url'] }}">{{ $m['title'] }}</a>@if (! $loop->last), @endif @endforeach</td></tr>
            @empty <tr><td colspan="5">None.</td></tr> @endforelse
        </tbody></table>
        <h3>Low click-through on page one: rewrite title and description</h3>
        <table tabindex="0"><thead><tr><th>Page</th><th>Impressions</th><th>CTR</th><th>Usual CTR</th><th>Position</th></tr></thead><tbody>
            @forelse ($search['low_ctr'] as $p)
                <tr><td>{{ $p['page'] }}</td><td>{{ $p['impressions'] }}</td><td>{{ round($p['ctr'] * 100, 1) }}%</td><td>{{ round($p['expected_ctr'] * 100, 1) }}%</td><td>{{ $p['position'] }}</td></tr>
            @empty <tr><td colspan="5">None.</td></tr> @endforelse
        </tbody></table>
        <h3>Content gaps: searched, but no published page</h3>
        <table tabindex="0"><thead><tr><th>Query</th><th>Impressions</th><th>Intent</th><th>Action</th></tr></thead><tbody>
            @forelse ($search['gaps'] as $g)
                <tr><td>{{ $g['query'] }}</td><td>{{ $g['impressions'] }}</td><td>{{ $g['intent'] }}</td><td>{{ $g['action'] }}</td></tr>
            @empty <tr><td colspan="4">None.</td></tr> @endforelse
        </tbody></table>
    @else
        <p>No search data yet. After the site is live and verified in Google Search Console: Performance → Export → CSV, then
            <code>php artisan seo:search:import export.zip --from=YYYY-MM-DD --to=YYYY-MM-DD</code>.</p>
    @endif

    <h2>Topic clusters to fill next</h2>
    @php $demandLabel = $clusters->first()?->demand['label'] ?? null; @endphp
    @if ($demandLabel === 'MOCK')<p><strong>Demand figures are MOCK (made up).</strong> Run <code>php artisan content:engine --demand=wikipedia</code> for a free, real interest signal.</p>@endif
    @if ($demandLabel === 'WIKIPEDIA_PAGEVIEWS')<p>Demand = views of the matching Wikipedia article in the last 60 days: interest in the topic, not Google search volume.</p>@endif
    <table tabindex="0">
        <thead><tr><th>Cluster</th><th>Records</th><th>Ready</th><th>Demand</th><th>Score</th><th>Wave</th></tr></thead>
        <tbody>
            @forelse ($clusters as $c)
                <tr><td>{{ $c->label ?: $c->cluster_key }}</td><td>{{ number_format($c->size) }}</td><td>{{ number_format($c->ready) }}</td>
                    <td>{{ isset($c->demand['volume']) ? number_format($c->demand['volume']) : '—' }} <small>{{ $c->demand['article'] ?? '' }}</small></td>
                    <td>{{ round((float) $c->opportunity_score, 1) }}</td><td>{{ $c->wave ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="6">No clusters. Run <code>php artisan content:engine --demand=wikipedia</code>.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
