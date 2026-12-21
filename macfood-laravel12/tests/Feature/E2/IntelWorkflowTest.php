<?php

namespace Tests\Feature\E2;

use App\Models\SeoAuditIssue as I;
use App\Models\SeoIntelRun;
use App\Models\SeoRecommendation as R;
use App\Models\SeoRecommendationEvent as E;
use App\Models\User;
use App\Seo\Intel\RecommendationWorkflow;
use InvalidArgumentException;
use LogicException;

/**
 * Stage E2.1: decisions of people — the state machine, the operator label,
 * the event log and the fields that may never change.
 */
class IntelWorkflowTest extends IntelTestCase
{
    private function one(): R
    {
        $this->analyze($this->auditRun([$this->issue('title_missing', I::CRITICAL, 'http://localhost/a')]));

        return $this->rec('title_missing');
    }

    public function test_the_full_path_to_done_is_logged_and_frees_the_open_key(): void
    {
        $rec = $this->one();
        $this->assertSame($rec->dedupe_key, $rec->open_key);

        $this->artisan('seo:recommendations:transition', ['id' => $rec->id, 'status' => 'reviewed', '--by' => 'Editor One', '--note' => 'Checked the page'])
            ->expectsOutputToContain("Recommendation #{$rec->id} is now REVIEWED.")
            ->expectsOutputToContain('a label, not authentication')
            ->assertSuccessful();
        $rec = $this->move($rec->fresh(), 'APPROVED', 'DONE');

        $this->assertSame(R::STATUS_DONE, $rec->status);
        $this->assertNull($rec->open_key);
        $this->assertSame(['Editor One', 'Editor One', 'Editor One'], [$rec->reviewed_by, $rec->decided_by, $rec->done_by]);
        $this->assertNotNull($rec->done_at);
        $events = E::query()->where('recommendation_id', $rec->id)->orderBy('id')->get();
        $this->assertSame([E::CREATED, E::TRANSITION, E::TRANSITION, E::TRANSITION], $events->pluck('event')->all());
        $this->assertSame([null, 'NEW', 'REVIEWED', 'APPROVED'], $events->pluck('from_status')->all());
        $this->assertSame(['NEW', 'REVIEWED', 'APPROVED', 'DONE'], $events->pluck('to_status')->all());
        $this->assertSame(['system', 'Editor One', 'Editor One', 'Editor One'], $events->pluck('actor')->all());
        $this->assertSame('Checked the page', $events[1]->note);
        $this->assertFalse($events[1]->meta['authenticated']);
    }

    public function test_rejected_is_reachable_from_every_open_status_and_final(): void
    {
        foreach ([[], ['REVIEWED'], ['REVIEWED', 'APPROVED']] as $i => $path) {
            $rec = R::query()->find($this->recFor("http://localhost/r{$i}")->id);
            $rec = $this->move($this->move($rec, ...$path), 'REJECTED');
            $this->assertSame(R::STATUS_REJECTED, $rec->status);
            $this->assertNull($rec->open_key);
            $this->assertNotNull($rec->decided_at);
        }
    }

    private function recFor(string $url): R
    {
        $this->later(1);
        $this->analyze($this->auditRun([$this->issue('title_missing', I::CRITICAL, $url)]));

        return $this->rec('title_missing', $url);
    }

    public function test_steps_outside_the_state_machine_are_refused_without_change(): void
    {
        $rec = $this->one();
        $refused = [
            [R::STATUS_NEW, 'APPROVED'], [R::STATUS_NEW, 'DONE'], [R::STATUS_NEW, 'NEW'],
        ];
        foreach ($refused as [, $to]) {
            $this->artisan('seo:recommendations:transition', ['id' => $rec->id, 'status' => $to, '--by' => 'Editor One'])
                ->expectsOutputToContain('cannot go from NEW to '.$to)->assertFailed();
        }
        $this->artisan('seo:recommendations:transition', ['id' => $rec->id, 'status' => 'CLOSED', '--by' => 'Editor One'])
            ->expectsOutputToContain('Unknown status CLOSED')->assertFailed();
        $this->artisan('seo:recommendations:transition', ['id' => 999, 'status' => 'REVIEWED', '--by' => 'Editor One'])
            ->expectsOutputToContain('No recommendation #999')->assertFailed();

        $done = $this->done($rec);
        foreach (R::STATUSES as $to) {
            $this->artisan('seo:recommendations:transition', ['id' => $done->id, 'status' => $to, '--by' => 'Editor One'])
                ->expectsOutputToContain('DONE is final')->assertFailed();
        }
        $this->assertSame(R::STATUS_DONE, $done->fresh()->status);
        $this->assertSame(4, E::query()->where('recommendation_id', $rec->id)->count());
    }

    public function test_the_operator_label_is_required_and_validated(): void
    {
        $rec = $this->one();
        foreach (['', '   ', "Editor\x07One", str_repeat('a', 256)] as $by) {
            $this->artisan('seo:recommendations:transition', ['id' => $rec->id, 'status' => 'REVIEWED', '--by' => $by])
                ->expectsOutputToContain('operator label (--by)')->assertFailed();
        }
        $this->artisan('seo:recommendations:transition', ['id' => $rec->id, 'status' => 'REVIEWED'])
            ->expectsOutputToContain('operator label (--by) is required')->assertFailed();
        $this->assertSame(R::STATUS_NEW, $rec->fresh()->status);
        $this->assertSame(1, E::query()->count());
    }

    public function test_a_label_that_matches_a_user_is_linked_in_the_event_metadata_only(): void
    {
        $user = User::query()->create(['name' => 'Ed', 'email' => 'ed@example.test', 'password' => 'x']);
        $rec = $this->one();

        RecommendationWorkflow::transition($rec->id, 'REVIEWED', (string) $user->id);
        RecommendationWorkflow::transition($rec->id, 'APPROVED', 'ed@example.test');
        RecommendationWorkflow::transition($rec->id, 'DONE', 'nobody@example.test');

        $meta = E::query()->where('event', E::TRANSITION)->orderBy('id')->pluck('meta')->all();
        $this->assertSame(['user_id' => $user->id, 'matched_by' => 'id'], array_intersect_key($meta[0], ['user_id' => 1, 'matched_by' => 1]));
        $this->assertSame(['user_id' => $user->id, 'matched_by' => 'email'], array_intersect_key($meta[1], ['user_id' => 1, 'matched_by' => 1]));
        $this->assertArrayNotHasKey('user_id', $meta[2]);
        $this->assertSame('nobody@example.test', $meta[2]['operator_label']);
        $this->assertSame('nobody@example.test', $rec->fresh()->done_by);
    }

    public function test_fixed_fields_cannot_change_and_history_cannot_be_deleted(): void
    {
        $rec = $this->one();
        foreach (['evidence' => ['x' => 1], 'evidence_hash' => str_repeat('0', 64), 'first_audit_run_id' => $rec->first_audit_run_id + 1,
            'dedupe_key' => str_repeat('1', 64), 'issue_key' => str_repeat('2', 64), 'rule_code' => 'other', 'priority' => 'P2', 'subject_key' => 'x'] as $field => $value) {
            try {
                $rec->fresh()->forceFill([$field => $value])->save();
                $this->fail("{$field} was changed");
            } catch (LogicException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
        $event = E::query()->first();
        foreach ([fn () => $rec->fresh()->delete(), fn () => $event->delete(), fn () => $event->forceFill(['note' => 'x'])->save(),
            fn () => SeoIntelRun::query()->first()->delete()] as $action) {
            try {
                $action();
                $this->fail('History was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, R::query()->count());
        $this->assertSame(1, E::query()->count());
        $this->assertSame(1, SeoIntelRun::query()->count());
    }

    public function test_the_list_and_show_commands_are_read_only(): void
    {
        $rec = $this->one();
        $counts = $this->intelCounts();

        $this->artisan('seo:recommendations')->expectsOutputToContain('title_missing')->expectsOutputToContain('1 of 1 shown')->assertSuccessful();
        $this->artisan('seo:recommendations', ['--status' => 'done'])->expectsOutputToContain('No recommendations.')->assertSuccessful();
        $this->artisan('seo:recommendations', ['--status' => 'closed'])->expectsOutputToContain('Unknown status')->assertFailed();
        $this->artisan('seo:recommendations', ['--id' => $rec->id])
            ->expectsOutputToContain("Recommendation #{$rec->id} — P1, NEW")
            ->expectsOutputToContain('"table": "seo_audit_issues"')
            ->expectsOutputToContain('not authenticated')
            ->assertSuccessful();
        $this->artisan('seo:recommendations', ['--limit' => 0])->expectsOutputToContain('at least 1')->assertFailed();
        $this->artisan('seo:recommendations', ['--id' => 999])->expectsOutputToContain('No recommendation #999')->assertFailed();

        $this->assertSame($counts, $this->intelCounts());
    }

    public function test_an_invalid_transition_through_the_service_throws(): void
    {
        $rec = $this->one();
        $this->expectException(InvalidArgumentException::class);
        RecommendationWorkflow::transition($rec->id, 'DONE', 'Editor One');
    }
}
