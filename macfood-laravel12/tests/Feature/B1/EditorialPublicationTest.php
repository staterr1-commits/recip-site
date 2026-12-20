<?php

namespace Tests\Feature\B1;

use App\Models\ArchiveRecipe;
use App\Models\EditorialDecision;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use App\Support\Publication\EditorialDecisions;
use App\Support\Publication\PublicationPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use LogicException;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ReadsSitemaps;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Package B1 — editorial publication: only editorial:publish (a person, a
 * reason, a journal row) sets "published", and only when the publication gate
 * has no other objection. A model save always stores "draft".
 */
class EditorialPublicationTest extends TestCase
{
    use GrantsPublication;
    use MakesArchiveRecords;
    use ReadsSitemaps;
    use ResetsDatabase;

    /** A draft archive record with everything else in place (cleared rights, granted permission, integrity ok). */
    private function readyArchiveDraft(string $slug = 'ready-pudding'): int
    {
        $id = $this->insertArchive(['source_slug' => $slug, 'title' => 'Ready Pudding', 'title_original' => 'Ready Pudding', 'status' => 'draft']);
        $this->makeVisible(PublicationPermission::TYPE_ARCHIVE_RECIPE, $id);

        return $id;
    }

    private function publish(string $type, int $id, array $options = []): PendingCommand
    {
        return $this->artisan('editorial:publish', array_merge(['type' => $type, 'id' => $id, '--by' => 'Ann Editor', '--reason' => 'Checked against the scan', '--yes' => true], $options));
    }

    public function test_a_model_save_never_publishes_or_marks_integrity_ok(): void
    {
        $recipe = Recipe::create(['title' => 'Soup', 'slug' => 'soup', 'status' => 'published', 'locale' => 'en']);
        $this->assertSame('draft', $recipe->fresh()->status);

        $recipe->status = 'published';
        $recipe->save();
        $this->assertSame('draft', $recipe->fresh()->status);

        $recipe->forceFill(['integrity_status' => 'ok'])->save();
        $this->assertSame('unchecked', $recipe->fresh()->integrity_status);

        foreach (['in_review', 'withdrawn', 'draft'] as $status) {
            $recipe->update(['status' => $status]);
            $this->assertSame($status, $recipe->fresh()->status);
        }

        $archive = ArchiveRecipe::findOrFail($this->insertArchive(['status' => 'draft']));
        $archive->forceFill(['status' => 'published', 'integrity_status' => 'ok'])->save();
        $this->assertSame('draft', $archive->fresh()->status);
        $this->assertSame('unchecked', $archive->fresh()->integrity_status);
    }

    public function test_changing_checked_content_resets_integrity(): void
    {
        $id = $this->insertArchive(['status' => 'draft']);
        DB::table('archive_recipes')->where('id', $id)->update(['integrity_status' => 'ok', 'integrity_checked_at' => now()]);
        $archive = ArchiveRecipe::findOrFail($id);
        $archive->update(['body_markdown' => 'changed']);
        $this->assertSame('unchecked', $archive->fresh()->integrity_status);
        $this->assertNull($archive->fresh()->integrity_checked_at);

        DB::table('archive_recipes')->where('id', $id)->update(['integrity_status' => 'ok']);
        ArchiveRecipe::findOrFail($id)->update(['needs_review' => true]); // not a checked column
        $this->assertSame('ok', ArchiveRecipe::findOrFail($id)->integrity_status);

        $recipe = Recipe::create(['title' => 'Soup', 'slug' => 'soup', 'locale' => 'en', 'instructions' => 'Boil.']);
        DB::table('recipes')->where('id', $recipe->id)->update(['integrity_status' => 'ok']);
        Recipe::findOrFail($recipe->id)->update(['instructions' => 'Boil longer.']);
        $this->assertSame('unchecked', Recipe::findOrFail($recipe->id)->integrity_status);
    }

    public function test_publish_makes_the_record_visible_and_journals_the_decision(): void
    {
        $id = $this->readyArchiveDraft();
        $this->get('/historical-recipes/victorian-britain/ready-pudding')->assertNotFound();

        $this->travelTo('2026-12-20 10:00:00');
        $this->publish('archive_recipe', $id)->assertSuccessful();

        $record = ArchiveRecipe::findOrFail($id);
        $this->assertSame('published', $record->status);
        $this->assertSame('2026-12-20 10:00:00', $record->published_at->format('Y-m-d H:i:s'));
        $decision = EditorialDecision::query()->sole();
        $this->assertSame(['archive_recipe', $id, 'publish', 'draft', 'published', 'Ann Editor', 'Checked against the scan'],
            [$decision->publishable_type, $decision->publishable_id, $decision->action, $decision->from_status, $decision->to_status, $decision->decided_by, $decision->reason]);

        $page = $this->get('/historical-recipes/victorian-britain/ready-pudding')->assertOk()->assertSee('Ready Pudding');
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $page->getContent(), $m);
        $this->assertSame('2026-12-20', json_decode($m[1], true)['datePublished']);
        $this->get('/historical-recipes/victorian-britain')->assertOk()->assertSee('Ready Pudding');
        $this->get('/search?q=Ready')->assertOk()->assertSee('Ready Pudding');
        $this->sitemapResponse()->assertSee('ready-pudding');
    }

    public function test_publish_is_refused_while_the_gate_has_any_other_objection(): void
    {
        $cases = [
            'integrity unchecked' => [fn (int $id) => DB::table('archive_recipes')->where('id', $id)->update(['integrity_status' => 'unchecked']), 'integrity_not_ok'],
            'integrity failed' => [fn (int $id) => DB::table('archive_recipes')->where('id', $id)->update(['integrity_status' => 'failed']), 'integrity_not_ok'],
            'review open' => [fn (int $id) => DB::table('archive_recipes')->where('id', $id)->update(['needs_review' => true]), 'needs_review_open'],
            'permission revoked' => [fn (int $id) => app(PublicationPermissions::class)->revoke('archive_recipe', $id, 'Ann Editor', 'no'), 'permission_revoked'],
            'no source' => [fn (int $id) => DB::table('archive_recipes')->where('id', $id)->update(['bibliographic_source_id' => null]), 'source_missing'],
            'demo list unavailable' => [fn (int $id) => config()->set('macfood.publication.demo_blocklist.sha256', null), 'demo_blocklist_unavailable'],
        ];

        foreach ($cases as $name => [$break, $reason]) {
            config()->set('macfood.publication.demo_blocklist.sha256', self::DEMO_FIXTURE_SHA256);
            $id = $this->readyArchiveDraft('case-'.md5($name));
            $break($id);

            try {
                app(EditorialDecisions::class)->publish('archive_recipe', $id, 'Ann Editor', 'try');
                $this->fail("{$name}: publication must be refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($reason, $e->getMessage(), $name);
            }
            $this->publish('archive_recipe', $id)->assertFailed();
            $this->assertSame('draft', DB::table('archive_recipes')->where('id', $id)->value('status'), $name);
            $this->assertNull(DB::table('archive_recipes')->where('id', $id)->value('published_at'), $name);
        }
        $this->assertSame(0, EditorialDecision::count());
    }

    public function test_rights_not_cleared_refuse_publication_of_a_regular_recipe(): void
    {
        $recipe = Recipe::create(['title' => 'Soup', 'slug' => 'soup', 'locale' => 'en']);
        $source = $this->makeSource(['profile' => 'legacy_themealdb', 'cleared' => false]);
        DB::table('recipes')->where('id', $recipe->id)->update(['bibliographic_source_id' => $source->id, 'integrity_status' => 'ok']);

        $this->publish('recipe', $recipe->id)->assertFailed();
        $this->assertSame('draft', $recipe->fresh()->status);
        $this->assertSame(0, EditorialDecision::count());
    }

    public function test_person_reason_and_confirmation_are_required_and_dry_run_writes_nothing(): void
    {
        $id = $this->readyArchiveDraft();

        $this->publish('archive_recipe', $id, ['--by' => ' '])->assertFailed();
        $this->publish('archive_recipe', $id, ['--reason' => ''])->assertFailed();
        $this->publish('archive_recipe', $id, ['type' => 'something'])->assertFailed();
        $this->artisan('editorial:publish', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Ann Editor', '--reason' => 'x'])
            ->expectsConfirmation('Record this decision?', 'no')->assertFailed();
        $this->publish('archive_recipe', $id, ['--dry-run' => true])->assertSuccessful();

        $this->assertSame('draft', ArchiveRecipe::findOrFail($id)->status);
        $this->assertSame(0, EditorialDecision::count());
    }

    public function test_withdraw_hides_the_record_and_the_journal_is_a_chain(): void
    {
        $id = $this->readyArchiveDraft();
        $this->publish('archive_recipe', $id)->assertSuccessful();
        $this->publish('archive_recipe', $id)->assertFailed(); // already published

        $this->artisan('editorial:withdraw', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Ann Editor', '--reason' => 'Error in the transcription', '--yes' => true])->assertSuccessful();
        $this->assertSame('withdrawn', ArchiveRecipe::findOrFail($id)->status);
        $this->get('/historical-recipes/victorian-britain/ready-pudding')->assertNotFound();
        $this->sitemapResponse()->assertDontSee('ready-pudding');
        $this->artisan('editorial:withdraw', ['type' => 'archive_recipe', 'id' => $id, '--by' => 'Ann Editor', '--reason' => 'again', '--yes' => true])->assertFailed();

        $this->publish('archive_recipe', $id)->assertSuccessful();
        $rows = EditorialDecision::query()->orderBy('id')->get();
        $this->assertSame(['publish', 'withdraw', 'publish'], $rows->pluck('action')->all());
        $this->assertSame([null, $rows[0]->id, $rows[1]->id], $rows->pluck('supersedes_id')->all());
    }

    public function test_journal_is_append_only(): void
    {
        $id = $this->readyArchiveDraft();
        $this->publish('archive_recipe', $id)->assertSuccessful();
        $decision = EditorialDecision::query()->sole();

        foreach ([fn () => $decision->update(['reason' => 'rewritten']), fn () => $decision->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('editorial decisions must be append-only');
            } catch (LogicException) {
                $this->assertSame('Checked against the scan', $decision->fresh()->reason);
            }
        }
    }

    public function test_a_regular_recipe_can_be_published_and_carries_its_publication_date(): void
    {
        $recipe = Recipe::create(['title' => 'Barley Soup', 'slug' => 'barley-soup', 'locale' => 'en', 'instructions' => 'Boil.']);
        $this->makeVisible(PublicationPermission::TYPE_RECIPE, $recipe->id);
        $this->get('/recipes/barley-soup')->assertNotFound();

        $this->travelTo('2026-12-21 08:00:00');
        $this->publish('recipe', $recipe->id)->assertSuccessful();
        $page = $this->get('/recipes/barley-soup')->assertOk();
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $page->getContent(), $m);
        $this->assertSame('2026-12-21', json_decode($m[1], true)['datePublished']);
    }

    /** Independent check of the code: no other application file writes the status "published". */
    public function test_only_editorial_decisions_writes_the_published_status(): void
    {
        $writers = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $code = $file->getContents();
            if (preg_match("/'status'\\s*=>\\s*(\\\$record::STATUS_PUBLISHED|[A-Za-z]+::STATUS_PUBLISHED|'published')/", $code)
                || preg_match('/->status\s*=\s*[A-Za-z:]*STATUS_PUBLISHED/', $code)) {
                $writers[] = $file->getRelativePathname();
            }
        }
        $this->assertSame(['Support/Publication/EditorialDecisions.php'], $writers);
    }
}
