<?php

namespace App\Console\Commands;

use App\Models\SeoRecommendation as R;
use App\Seo\Intel\IntelAnalyzer;
use Illuminate\Console\Command;

/**
 * Stage E2.1: lists SEO recommendations, or shows one with its evidence and
 * history. Read-only.
 */
class SeoRecommendations extends Command
{
    protected $signature = 'seo:recommendations
        {--id= : Show one recommendation with its evidence and events}
        {--status= : Only this status (NEW, REVIEWED, APPROVED, REJECTED, DONE)}
        {--rule= : Only this rule code}
        {--limit=50 : Most recommendations listed}';

    protected $description = 'SEO intelligence (E2.1): list SEO recommendations or show one (read-only)';

    public function handle(): int
    {
        if (! IntelAnalyzer::enabled()) {
            $this->error('SEO intelligence is disabled. Set SEO_AI_INTEL_ENABLED=true (config/seo_ai.php) to run it.');

            return self::FAILURE;
        }

        if ($this->option('id') !== null) {
            return $this->show((string) $this->option('id'));
        }

        $status = $this->option('status') !== null ? strtoupper(trim((string) $this->option('status'))) : null;
        if ($status !== null && ! in_array($status, R::STATUSES, true)) {
            $this->error('Unknown status; use one of '.implode(', ', R::STATUSES).'.');

            return self::FAILURE;
        }
        if (! ctype_digit((string) $this->option('limit')) || (int) $this->option('limit') < 1) {
            $this->error('--limit must be a whole number of at least 1.');

            return self::FAILURE;
        }

        $query = R::query()->orderBy('priority')->orderBy('id');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($this->option('rule') !== null) {
            $query->where('rule_code', (string) $this->option('rule'));
        }
        $total = (clone $query)->count();
        $rows = $query->limit((int) $this->option('limit'))->get()->map(fn (R $r) => [
            $r->id, $r->priority, $r->status, $r->rule_code, $r->check_code,
            mb_strimwidth($r->subject_key, 0, 60, '…'), $r->last_seen_audit_run_id, $r->verification ?? '-',
        ])->all();

        if ($rows === []) {
            $this->line('No recommendations.');

            return self::SUCCESS;
        }
        $this->table(['Id', 'Priority', 'Status', 'Rule', 'Code', 'Subject', 'Last seen in audit', 'Fix verification'], $rows);
        $this->line(count($rows)." of {$total} shown. Use --id=<id> for evidence and history.");

        return self::SUCCESS;
    }

    private function show(string $id): int
    {
        $rec = ctype_digit($id) ? R::query()->find((int) $id) : null;
        if ($rec === null) {
            $this->error("No recommendation #{$id}.");

            return self::FAILURE;
        }

        $this->info("Recommendation #{$rec->id} — {$rec->priority}, {$rec->status}");
        $this->table(['Field', 'Value'], [
            ['Rule', "{$rec->rule_code} ({$rec->rule_version})"],
            ['Source channel', $rec->source_channel],
            ['Check', "{$rec->check_group} / {$rec->check_code} ({$rec->severity})"],
            ['Subject', "{$rec->subject_type}: {$rec->subject_key}"],
            ['Confidence', $rec->confidence],
            ['Problem', $rec->problem],
            ['Proposed action', $rec->proposed_action],
            ['First / last seen in audit run', "#{$rec->first_audit_run_id} / #{$rec->last_seen_audit_run_id}"],
            ['Previous recommendation', $rec->previous_recommendation_id !== null ? '#'.$rec->previous_recommendation_id : '-'],
            ['Fix verification', ($rec->verification ?? '-').($rec->verified_audit_run_id !== null ? " (audit run #{$rec->verified_audit_run_id})" : '')],
            ['Evidence hash', $rec->evidence_hash],
        ]);
        $this->line('Evidence:');
        $this->line((string) json_encode($rec->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        $events = $rec->events()->orderBy('id')->get()->map(fn ($e) => [
            $e->created_at?->toDateTimeString(), $e->event, trim(($e->from_status ?? '').' → '.($e->to_status ?? ''), ' →'), $e->actor, $e->note ?? '',
        ])->all();
        $this->table(['When', 'Event', 'Status', 'By (label, not authenticated)', 'Note'], $events);

        return self::SUCCESS;
    }
}
