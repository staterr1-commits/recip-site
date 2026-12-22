<?php

namespace Tests\Feature\Catalog;

use App\Models\ArchiveRecipe;
use App\Models\MediaAsset;
use App\Models\MediaAttachment;
use App\Models\SeoAltEvent;
use App\Models\SeoAltText;
use App\Seo\Alt\AltProposal;
use App\Seo\Alt\AltQualityChecker;
use App\Seo\Alt\AltVisionProvider;
use App\Seo\Alt\AltWorkflow;
use App\Support\Media\RecipeImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesArchiveRecords;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

class MediaAndAltTest extends TestCase
{
    use MakesArchiveRecords;
    use ResetsDatabase;

    private function asset(array $o = []): MediaAsset
    {
        return MediaAsset::query()->create($o + [
            'kind' => 'image', 'source_type' => MediaAsset::SOURCE_EXTERNAL, 'external_url' => 'https://example.test/a.jpg',
            'origin' => 'test', 'permission_status' => MediaAsset::PERMISSION_UNKNOWN, 'dedupe_key' => hash('sha256', uniqid('', true)),
        ]);
    }

    public function test_quality_checker_flags_bad_alt_texts(): void
    {
        $c = new AltQualityChecker(3, 125);
        $this->assertSame(['alt_empty'], $c->check('  '));
        $this->assertContains('alt_generic', $c->check('food photo image'));
        $this->assertContains('alt_redundant_prefix', $c->check('Image of a bowl of soup'));
        $this->assertContains('alt_too_short', $c->check('Soup'));
        $this->assertContains('alt_too_long', $c->check(str_repeat('word ', 40)));
        $this->assertContains('alt_repeats_title', $c->check('Boiled Pudding', 'Boiled pudding'));
        $this->assertContains('alt_duplicate', $c->check('A bowl of red soup', null, ['a bowl of RED soup!']));
        $this->assertSame([], $c->check('A bowl of red soup with bread on a wooden table', 'Tomato Soup'));
    }

    public function test_missing_or_unpermitted_image_is_never_described(): void
    {
        $this->app->bind(AltVisionProvider::class, fn () => new class implements AltVisionProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function model(): ?string
            {
                return 'fake-1';
            }

            public function describe(string $imageBytes, string $mime, array $context): ?AltProposal
            {
                return new AltProposal('A golden pie on a plate');
            }
        });
        $workflow = app(AltWorkflow::class);

        $external = $this->asset();
        $this->assertSame('no_local_image', $workflow->propose($external)['reason']);

        Storage::fake('local');
        Storage::disk('local')->put('img/a.jpg', 'bytes');
        $notGranted = $this->asset(['source_type' => MediaAsset::SOURCE_LOCAL, 'storage_disk' => 'local', 'storage_path' => 'img/a.jpg']);
        $this->assertSame('permission_not_granted', $workflow->propose($notGranted)['reason']);

        $missing = $this->asset(['source_type' => MediaAsset::SOURCE_LOCAL, 'storage_disk' => 'local', 'storage_path' => 'img/none.jpg', 'permission_status' => 'granted', 'license' => 'CC0']);
        $this->assertSame('image_file_missing', $workflow->propose($missing)['reason']);

        $this->assertSame(0, SeoAltText::query()->count());
        $this->assertSame(3, SeoAltEvent::query()->where('event', 'refused')->count());

        $ok = $this->asset(['source_type' => MediaAsset::SOURCE_LOCAL, 'storage_disk' => 'local', 'storage_path' => 'img/a.jpg', 'permission_status' => 'granted', 'license' => 'CC0', 'file_sha256' => hash('sha256', 'bytes')]);
        $result = $workflow->propose($ok, ['title' => 'Apple Pie']);
        $this->assertSame('proposed', $result['status']);
        $this->assertSame(SeoAltText::STATUS_PROPOSED, $result['alt']->status, 'never auto-approved');
        $this->assertSame('fake', $result['alt']->provider);
    }

    public function test_default_provider_describes_nothing(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('img/a.jpg', 'bytes');
        $asset = $this->asset(['source_type' => MediaAsset::SOURCE_LOCAL, 'storage_disk' => 'local', 'storage_path' => 'img/a.jpg', 'permission_status' => 'granted', 'license' => 'CC0']);
        $this->assertSame('provider_returned_nothing:none', app(AltWorkflow::class)->propose($asset)['reason']);
        $this->assertSame(0, SeoAltText::query()->count());
    }

    public function test_approval_supersedes_and_events_are_append_only(): void
    {
        $asset = $this->asset();
        $workflow = app(AltWorkflow::class);
        $first = $workflow->write($asset, 'A bowl of soup with herbs', 'tester');
        $workflow->approve($first, 'tester');
        $second = $workflow->write($asset, 'A bowl of green soup with herbs', 'tester');
        $workflow->approve($second, 'tester');

        $this->assertSame(SeoAltText::STATUS_SUPERSEDED, $first->fresh()->status);
        $this->assertSame('A bowl of green soup with herbs', AltWorkflow::currentAlt($asset));
        $this->expectException(\DomainException::class);
        $workflow->approve($first->fresh(), 'tester');
    }

    public function test_alt_events_cannot_be_changed(): void
    {
        $asset = $this->asset();
        app(AltWorkflow::class)->write($asset, 'A bowl of soup with herbs', 'tester');
        $this->expectException(\LogicException::class);
        SeoAltEvent::query()->first()->update(['actor' => 'x']);
    }

    public function test_recipe_image_needs_local_granted_file_and_approved_alt(): void
    {
        $id = $this->insertArchive();
        $recipe = ArchiveRecipe::query()->findOrFail($id);
        $asset = $this->asset(['source_type' => MediaAsset::SOURCE_LOCAL, 'storage_disk' => 'public', 'storage_path' => 'img/p.jpg']);
        MediaAttachment::query()->create(['media_asset_id' => $asset->id, 'attachable_type' => 'archive_recipe', 'attachable_id' => $id]);

        $this->assertNull(RecipeImage::for($recipe), 'permission unknown');
        $asset->update(['permission_status' => 'granted', 'license' => 'CC BY 4.0']);
        $this->assertNull(RecipeImage::for($recipe), 'no approved ALT');
        $workflow = app(AltWorkflow::class);
        $workflow->approve($workflow->write($asset, 'A steamed suet pudding on a plate', 'tester'), 'tester');
        $image = RecipeImage::for($recipe);
        $this->assertNotNull($image);
        $this->assertSame('A steamed suet pudding on a plate', $image->alt);
        $this->assertArrayHasKey('image', $recipe->toSchemaOrg());
    }

    public function test_legacy_image_references_are_registered_but_never_displayable(): void
    {
        DB::table('categories')->insert(['id' => 1, 'name' => 'C', 'slug' => 'c', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cuisines')->insert(['id' => 1, 'name' => 'K', 'slug' => 'k', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2] as $n) {
            DB::table('recipes')->insert(['id' => $n, 'title' => "R{$n}", 'slug' => "r{$n}", 'category_id' => 1, 'cuisine_id' => 1,
                'image_url' => "https://www.themealdb.com/images/{$n}.jpg", 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->artisan('media:import-legacy-references')->assertSuccessful();
        $this->artisan('media:import-legacy-references')->assertSuccessful();

        $this->assertSame(2, MediaAsset::query()->count());
        $this->assertSame(2, MediaAttachment::query()->count());
        $this->assertSame(['unknown'], MediaAsset::query()->pluck('permission_status')->unique()->values()->all());
        $this->assertFalse(MediaAsset::query()->first()->isDisplayable());
        $this->artisan('seo:alt:audit')->assertSuccessful();
        $this->artisan('seo:alt:propose', ['--dry-run' => true])->assertSuccessful();
    }
}
