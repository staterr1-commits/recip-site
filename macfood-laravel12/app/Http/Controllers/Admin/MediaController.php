<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\SeoAltPropose;
use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\SeoAltText;
use App\Seo\Alt\AltWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Image registry and SEO Alt AI review. Permission and licence of an image
 * are recorded here; an image is shown on the site only when it has a local
 * file, a licence or credit, and permission "granted".
 */
class MediaController extends Controller
{
    public function index(Request $request): View
    {
        $query = MediaAsset::query()->withCount('attachments')->orderBy('id');
        if (in_array($p = $request->query('permission'), MediaAsset::PERMISSIONS, true)) {
            $query->where('permission_status', $p);
        }

        return view('admin.media.index', [
            'assets' => $query->paginate(50)->withQueryString(),
            'pendingAlts' => SeoAltText::query()->where('status', SeoAltText::STATUS_PROPOSED)->with('asset')->latest('id')->limit(50)->get(),
        ]);
    }

    public function show(MediaAsset $asset): View
    {
        return view('admin.media.show', ['asset' => $asset->load(['attachments', 'altTexts'])]);
    }

    public function update(Request $request, MediaAsset $asset): RedirectResponse
    {
        $data = $request->validate([
            'credit' => ['nullable', 'string', 'max:255'],
            'license' => ['nullable', 'string', 'max:100'],
            'license_url' => ['nullable', 'url', 'max:2048'],
            'permission_status' => ['required', 'in:'.implode(',', MediaAsset::PERMISSIONS)],
            'permission_evidence' => ['nullable', 'string', 'max:5000'],
        ]);
        if ($data['permission_status'] === MediaAsset::PERMISSION_GRANTED && trim((string) ($data['permission_evidence'] ?? '')) === '') {
            return back()->withErrors(['permission_evidence' => 'A granted permission needs evidence (who granted it, where it is recorded).']);
        }
        $asset->update($data);

        return back()->with('status', 'Image record updated.');
    }

    public function writeAlt(Request $request, MediaAsset $asset, AltWorkflow $workflow): RedirectResponse
    {
        $text = $request->validate(['alt_text' => ['required', 'string', 'max:250']])['alt_text'];
        $alt = $workflow->write($asset, $text, 'admin:'.$request->user()->email, $request->user()->id,
            SeoAltPropose::contextFor($asset->load('attachments')));

        return back()->with('status', 'ALT proposal saved'.($alt->issues ? ' (issues: '.implode(', ', $alt->issues).')' : '').'.');
    }

    public function decideAlt(Request $request, SeoAltText $alt, AltWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'reason' => ['nullable', 'string', 'max:500']]);
        $actor = 'admin:'.$request->user()->email;
        try {
            $data['decision'] === 'approve'
                ? $workflow->approve($alt, $actor, $request->user()->id)
                : $workflow->reject($alt, $actor, $request->user()->id, $data['reason'] ?? null);
        } catch (\DomainException $e) {
            return back()->withErrors(['alt' => $e->getMessage()]);
        }

        return back()->with('status', 'ALT text '.($data['decision'] === 'approve' ? 'approved' : 'rejected').'.');
    }
}
