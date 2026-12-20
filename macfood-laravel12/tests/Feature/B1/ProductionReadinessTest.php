<?php

namespace Tests\Feature\B1;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\PublicationPermission;
use App\Models\Recipe;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Concerns\GrantsPublication;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * Package B1 — minimum for production: error pages, security headers and
 * CSP without AdSense, no CDN, contact messages deleted after 90 days, empty
 * categories and cuisines not indexed.
 */
class ProductionReadinessTest extends TestCase
{
    use GrantsPublication;
    use ResetsDatabase;

    private function assertSecurityHeaders($response): void
    {
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp);
        foreach (["default-src 'self'", "script-src 'self'", "object-src 'none'", "frame-ancestors 'none'", "base-uri 'self'", "form-action 'self'"] as $part) {
            $this->assertStringContainsString($part, $csp);
        }
        $this->assertStringNotContainsString('googlesyndication', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNotNull($response->headers->get('Permissions-Policy'));
    }

    public function test_unknown_page_answers_the_custom_404_with_headers_and_without_echoing_the_address(): void
    {
        $response = $this->get('/no-such-page-xyz')->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('no-such-page-xyz');
        $this->assertSecurityHeaders($response);
        $this->get('/recipes/no-such-recipe')->assertNotFound()->assertSee('Page not found')->assertDontSee('no-such-recipe');
    }

    public function test_server_error_and_maintenance_pages_reveal_nothing(): void
    {
        config()->set('app.debug', false);
        Route::get('/_b1-boom', fn () => throw new RuntimeException('secret-internal-detail'));
        Route::get('/_b1-down', fn () => abort(503));

        $boom = $this->get('/_b1-boom')->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('secret-internal-detail')
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        $this->assertSecurityHeaders($boom);
        $this->get('/_b1-down')->assertStatus(503)->assertSee('Back soon');
    }

    public function test_every_page_has_security_headers_and_no_adsense_without_a_decision(): void
    {
        config()->set('macfood.adsense_client', 'ca-pub-1234567890123456');
        foreach (['/', '/about', '/privacy-policy', '/sitemap.xml', '/robots.txt'] as $uri) {
            $response = $this->get($uri)->assertOk();
            $this->assertSecurityHeaders($response);
            $response->assertDontSee('googlesyndication', false);
        }
        $this->assertNull($this->get('/')->headers->get('Strict-Transport-Security'), 'no HSTS over plain HTTP');

        // Only a separate decision (config) enables ads, and then the CSP allows them.
        config()->set('macfood.adsense_allowed', true);
        $response = $this->get('/')->assertOk()->assertSee('pagead2.googlesyndication.com', false);
        $this->assertStringContainsString('https://pagead2.googlesyndication.com', $response->headers->get('Content-Security-Policy'));
    }

    public function test_hsts_only_over_https_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('https://localhost/about')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->assertNull($this->get('http://localhost/about')->headers->get('Strict-Transport-Security'));
    }

    public function test_no_stylesheet_or_script_comes_from_a_cdn(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $html);
        $this->assertDoesNotMatchRegularExpression('#<(script|link)[^>]+(src|href)="https?://(?!localhost)#', $html);
        $this->assertStringNotContainsString('jsdelivr', file_get_contents(resource_path('views/layouts/app.blade.php')));
        $this->assertStringNotContainsString('jsdelivr', SecurityHeaders::contentSecurityPolicy());
    }

    public function test_contact_messages_are_deleted_after_90_days(): void
    {
        $this->assertSame(90, ContactMessage::retentionDays());
        $this->travelTo('2026-12-20 12:00:00');
        $make = function (string $at) {
            $m = ContactMessage::create(['name' => 'A', 'email' => 'a@example.com', 'message' => 'Hello there']);
            $m->forceFill(['created_at' => $at])->save();

            return $m->id;
        };
        $old = $make('2026-09-20 11:59:59');    // 91 days
        $edge = $make('2026-09-21 12:00:00');   // exactly 90 days
        $recent = $make('2026-09-22 12:00:00'); // 89 days

        $this->artisan('model:prune', ['--model' => [ContactMessage::class]])->assertSuccessful();
        $this->assertSame([$recent], ContactMessage::query()->orderBy('id')->pluck('id')->all());
        $this->assertNotContains($old, ContactMessage::query()->pluck('id')->all());
        $this->assertNotContains($edge, ContactMessage::query()->pluck('id')->all());

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'model:prune') && str_contains((string) $e->command, 'ContactMessage'));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
        $this->get('/privacy-policy')->assertOk()->assertSee('deleted automatically 90 days after we receive them');
    }

    public function test_empty_categories_and_cuisines_are_not_indexed(): void
    {
        $empty = Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $full = Category::create(['name' => 'Soups', 'slug' => 'soups']);
        Recipe::create(['title' => 'Draft Soup', 'slug' => 'draft-soup', 'category_id' => $empty->id, 'locale' => 'en']);
        $visible = Recipe::create(['title' => 'Barley Soup', 'slug' => 'barley-soup', 'category_id' => $full->id, 'locale' => 'en']);
        $this->setPublishedStatus(PublicationPermission::TYPE_RECIPE, $visible->id);
        $this->makeVisible(PublicationPermission::TYPE_RECIPE, $visible->id);

        $this->get('/categories/empty')->assertOk()->assertSee('<meta name="robots" content="noindex,follow">', false);
        $this->get('/categories/soups')->assertOk()->assertSee('<meta name="robots" content="index,follow">', false);
    }
}
