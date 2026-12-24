<?php

namespace Tests\Feature\Launch;

use App\Mail\ContactMessageReceived;
use App\Models\ContactMessage;
use App\Models\User;
use App\Support\Http\HostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

/** Launch fixes of the technical audit of 2026-12-23 (P-2, P-3, P-4, P-6, staging). */
class LaunchReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Trusted host patterns are static in Symfony: start from none.
        SymfonyRequest::setTrustedHosts([]);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => true])->save();

        return $user;
    }

    // ---- Staging: not indexable unless the owner turns it on ---------------

    public function test_site_is_not_indexable_by_default(): void
    {
        config(['macfood.indexable' => false]);

        $this->get('/about')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        $this->get('/robots.txt')->assertOk()->assertSeeText("User-agent: *\nDisallow: /", false)->assertDontSee('Sitemap:');
    }

    public function test_indexable_site_keeps_normal_robots_rules(): void
    {
        config(['macfood.indexable' => true]);

        $about = $this->get('/about')->assertOk();
        $this->assertNull($about->headers->get('X-Robots-Tag'));
        $about->assertSee('<meta name="robots" content="index,follow">', false);
        $this->get('/robots.txt')->assertSee('Disallow: /admin')->assertSee('Sitemap:');
    }

    public function test_default_config_value_is_fail_safe(): void
    {
        $config = require base_path('config/macfood.php');
        // phpunit.xml sets SITE_INDEXABLE=true; without it the value is false.
        putenv('SITE_INDEXABLE');
        unset($_ENV['SITE_INDEXABLE'], $_SERVER['SITE_INDEXABLE']);
        $fresh = require base_path('config/macfood.php');
        putenv('SITE_INDEXABLE=true');
        $_ENV['SITE_INDEXABLE'] = $_SERVER['SITE_INDEXABLE'] = 'true';

        $this->assertTrue($config['indexable']);
        $this->assertFalse($fresh['indexable']);
    }

    // ---- Host header (P-2) --------------------------------------------------

    public function test_trusted_hosts_are_the_app_url_host_and_listed_extras_only(): void
    {
        config(['app.url' => 'https://staging.macfood.example', 'macfood.trusted_hosts' => ['www.macfood.example']]);

        $patterns = HostGuard::patterns();
        $this->assertSame(['^staging\.macfood\.example$', '^www\.macfood\.example$'], $patterns);
        $match = fn (string $host) => (bool) array_filter($patterns, fn ($p) => preg_match('/'.$p.'/i', $host));
        $this->assertTrue($match('staging.macfood.example'));
        $this->assertFalse($match('evil.example'));
        $this->assertFalse($match('evil.staging.macfood.example'));
        $this->assertFalse($match('staging.macfood.example.evil.example'));
    }

    public function test_a_foreign_host_header_is_refused(): void
    {
        config(['app.url' => 'https://staging.macfood.example']);
        // TrustHosts is skipped in local development and tests: act as production.
        $this->app['env'] = 'production';

        try {
            $evil = $this->get('http://evil.example/about')->status();
            $evilSitemap = $this->get('http://evil.example/sitemap.xml')->status();
            $own = $this->get('http://staging.macfood.example/about')->status();
        } finally {
            $this->app['env'] = 'testing';
            SymfonyRequest::setTrustedHosts([]);
        }
        $this->assertSame([400, 400, 200], [$evil, $evilSitemap, $own]);
    }

    public function test_urls_use_app_url_not_the_request(): void
    {
        config(['app.url' => 'https://staging.macfood.example']);
        HostGuard::pinRootUrl();

        try {
            // Plain http and a port behind a proxy: links still name APP_URL.
            $html = $this->get('http://staging.macfood.example:8080/about')->assertOk()->getContent();
            $xml = $this->get('http://staging.macfood.example:8080/sitemap.xml')->assertOk()->getContent();
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
        $this->assertStringContainsString('<link rel="canonical" href="https://staging.macfood.example/about">', $html);
        $this->assertStringContainsString('<loc>https://staging.macfood.example/sitemap-pages.xml</loc>', $xml);
        $this->assertStringNotContainsString(':8080', $html.$xml);
    }

    // ---- Health check (P-3) -------------------------------------------------

    public function test_health_reports_ok_without_session_cookies(): void
    {
        $r = $this->get('/health')->assertOk()->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'cache' => 'ok', 'storage' => 'ok']]);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertEmpty($r->headers->getCookies());
    }

    public function test_health_answers_503_when_the_database_is_down_and_leaks_nothing(): void
    {
        config([
            'database.connections.broken' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'nope', 'username' => 'nope', 'password' => 'secret-should-not-leak'],
            'database.default' => 'broken',
        ]);

        try {
            $r = $this->get('/health');
        } finally {
            // RefreshDatabase rolls back on the default connection.
            config(['database.default' => 'sqlite']);
        }
        $r->assertStatus(503)->assertJsonPath('status', 'fail')->assertJsonPath('checks.database', 'fail');
        // No rate limiter on /health: its cache store may be the database that is down.
        $this->assertEmpty(array_filter(app('router')->getRoutes()->getByName('health')->gatherMiddleware(), fn ($m) => str_starts_with((string) $m, 'throttle')));
        $this->assertStringNotContainsString('secret-should-not-leak', $r->getContent());
        $this->assertStringNotContainsString('127.0.0.1', $r->getContent());
    }

    // ---- Rate limits (P-6) --------------------------------------------------

    public function test_search_and_browse_are_rate_limited_per_ip(): void
    {
        config(['macfood.rate_limits.search' => 3, 'macfood.rate_limits.listing' => 3]);

        foreach (range(1, 3) as $i) {
            $this->get('/search?q=bread')->assertOk();
            $this->get('/historical-recipes/browse')->assertOk();
        }
        $this->get('/search?q=bread')->assertStatus(429)->assertSee('Too many requests');
        $this->get('/historical-recipes/browse')->assertStatus(429);
        // Another visitor is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->get('/search?q=bread')->assertOk();
    }

    // ---- Contact messages (P-4) ---------------------------------------------

    private function sendContact(): void
    {
        $this->post('/contact', ['name' => 'Ann', 'email' => 'ann@example.com', 'subject' => "Hello\r\nBcc: x@evil.example", 'message' => 'A message long enough.'])
            ->assertRedirect(route('contact'));
    }

    public function test_contact_message_is_stored_and_mailed_to_the_owner(): void
    {
        Mail::fake();
        config(['macfood.contact_notify_to' => 'owner@example.org']);

        $this->sendContact();

        $m = ContactMessage::query()->sole();
        $this->assertNotNull($m->notified_at);
        Mail::assertSent(ContactMessageReceived::class, function (ContactMessageReceived $mail) {
            $mail->assertHasReplyTo('ann@example.com');
            $this->assertStringNotContainsString("\n", $mail->envelope()->subject);

            return $mail->hasTo('owner@example.org');
        });
    }

    public function test_a_mail_failure_keeps_the_message_and_the_retry_sends_it(): void
    {
        config([
            'macfood.contact_notify_to' => 'owner@example.org',
            'mail.mailers.down' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'user-secret', 'password' => 'pass-secret', 'timeout' => 2],
            'mail.default' => 'down',
        ]);
        app('mail.manager')->forgetMailers();

        $this->sendContact();

        $m = ContactMessage::query()->sole();
        $this->assertNull($m->notified_at);

        config(['mail.default' => 'array']);
        app('mail.manager')->forgetMailers();
        $this->artisan('macfood:contact-notify')->assertSuccessful();
        $this->assertNotNull($m->fresh()->notified_at);
        $this->assertCount(1, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());

        // Already sent: the retry sends nothing twice.
        $this->artisan('macfood:contact-notify')->assertSuccessful();
        $this->assertCount(1, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_without_a_recipient_messages_are_only_stored(): void
    {
        Mail::fake();
        config(['macfood.contact_notify_to' => null]);

        $this->sendContact();

        $this->assertSame(1, ContactMessage::query()->count());
        Mail::assertNothingSent();
    }

    public function test_admin_can_read_messages_and_others_cannot(): void
    {
        $m = ContactMessage::create(['name' => 'Ann <b>', 'email' => 'ann@example.com', 'subject' => 'Hi', 'message' => '<script>alert(1)</script>']);

        $this->get('/admin/messages')->assertRedirect();
        $this->actingAs(User::factory()->create())->get('/admin/messages')->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/messages')->assertOk()->assertSee('Ann &lt;b&gt;', false)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actingAs($admin)->get('/admin/messages/'.$m->id)->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert', false);
        $this->assertNotNull($m->fresh()->read_at);
        $this->assertSame(1, ContactMessage::query()->count());
    }
}
