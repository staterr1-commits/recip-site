<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentCluster;
use App\Models\SeoAuditIssue;
use App\Models\SeoAuditRun;
use App\Models\SeoRecommendation;
use App\Seo\Intel\IntelAnalyzer;
use App\Seo\Intel\RecommendationWorkflow;
use App\Seo\Search\SearchOpportunities;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The SEO workspace for editors: what the last technical audit found, the
 * recommendations waiting for a decision, what search data says to work on,
 * and which topic clusters to fill next. Read-only except recommendation
 * status changes (the same workflow as seo:recommendations:transition).
 */
class SeoController extends Controller
{
    public function index(): View
    {
        $run = SeoAuditRun::query()->where('status', SeoAuditRun::STATUS_COMPLETED)->orderByDesc('id')->first();
        $issues = $run === null ? collect() : SeoAuditIssue::query()->where('seo_audit_run_id', $run->id)
            ->select('check_group', 'check_code', 'severity', DB::raw('count(*) as n'))
            ->groupBy('check_group', 'check_code', 'severity')->get()
            ->sortBy(fn ($r) => [array_search($r->severity, SeoAuditIssue::SEVERITIES, true), -$r->n])->values();

        return view('admin.seo.index', [
            'run' => $run,
            'issues' => $issues,
            'recommendations' => SeoRecommendation::query()->whereIn('status', SeoRecommendation::OPEN_STATUSES)
                ->orderBy('priority')->orderByDesc('id')->limit(50)->get(),
            'recommendationCounts' => SeoRecommendation::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'intelEnabled' => IntelAnalyzer::enabled(),
            'search' => (new SearchOpportunities((array) config('seo_ai.search')))->build(15),
            'clusters' => ContentCluster::query()->orderByDesc('opportunity_score')->limit(15)->get(),
        ]);
    }

    public function issues(Request $request): View
    {
        $run = SeoAuditRun::query()->where('status', SeoAuditRun::STATUS_COMPLETED)->orderByDesc('id')->firstOrFail();
        $code = (string) $request->query('code', '');
        $issues = SeoAuditIssue::query()->where('seo_audit_run_id', $run->id)
            ->when($code !== '', fn ($q) => $q->where('check_code', $code))
            ->orderBy('id')->paginate(50)->withQueryString();

        return view('admin.seo.issues', ['run' => $run, 'issues' => $issues, 'code' => $code]);
    }

    public function transition(Request $request, SeoRecommendation $recommendation): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', SeoRecommendation::STATUSES)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if (! IntelAnalyzer::enabled()) {
            return back()->with('status', 'SEO intelligence is switched off (SEO_AI_INTEL_ENABLED).');
        }
        try {
            RecommendationWorkflow::transition($recommendation->id, $data['status'], 'admin:'.$request->user()->email, $data['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('status', $e->getMessage());
        }

        return back()->with('status', "Recommendation #{$recommendation->id} is now {$data['status']}.");
    }
}
