<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * The owner signs in to the admin area with Google; no other Google account
 * can, and nobody can register.
 */
class GoogleOwnerLoginTest extends TestCase
{
    use ResetsDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret', 'services.google.redirect' => 'http://localhost/admin/auth/google/callback']);
    }

    private function googleReturns(string $email, string $id = 'g-123', bool $verified = true): void
    {
        $user = (new GoogleUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])->map(['id' => $id, 'email' => $email, 'name' => 'Owner']);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function owner(): User
    {
        $this->assertSame(0, Artisan::call('admin:owner', ['email' => 'Owner@Example.com']));

        return User::query()->where('email', 'owner@example.com')->firstOrFail();
    }

    public function test_owner_command_creates_one_administrator_and_is_repeatable(): void
    {
        $owner = $this->owner();
        $this->assertTrue($owner->is_admin);
        $this->assertNull($owner->google_id);
        $this->assertSame(0, Artisan::call('admin:owner', ['email' => 'owner@example.com']));
        $this->assertSame(1, User::count());
    }

    public function test_login_page_offers_google_and_redirects_to_google(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('Sign in with Google');
        $location = $this->get('/admin/auth/google')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/auth', $location);
        $this->assertStringContainsString('client_id=test-client', $location);
        $this->assertStringContainsString(urlencode('http://localhost/admin/auth/google/callback'), $location);
        $this->assertStringContainsString('prompt=select_account', $location);
    }

    public function test_owner_signs_in_with_google_and_the_account_is_bound(): void
    {
        $owner = $this->owner();
        $this->googleReturns('owner@example.com');

        $this->get('/admin/auth/google/callback?code=x&state=y')->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($owner);
        $this->assertSame('g-123', $owner->fresh()->google_id);
        $this->get('/admin')->assertOk();
    }

    public function test_other_google_accounts_are_refused_and_nobody_registers(): void
    {
        $this->owner();
        $this->googleReturns('stranger@example.com');

        $this->get('/admin/auth/google/callback?code=x&state=y')->assertRedirect(route('admin.login'));
        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_a_different_google_account_with_the_same_address_is_refused_after_binding(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['google_id' => 'g-123'])->save();
        $this->googleReturns('owner@example.com', 'g-999');

        $this->get('/admin/auth/google/callback?code=x&state=y')->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_unverified_email_and_cancelled_sign_in_are_refused(): void
    {
        $this->owner();
        $this->googleReturns('owner@example.com', 'g-123', false);
        $this->get('/admin/auth/google/callback?code=x&state=y')->assertRedirect(route('admin.login'));
        $this->assertGuest();

        $this->get('/admin/auth/google/callback?error=access_denied')->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_google_routes_are_closed_until_configured(): void
    {
        config(['services.google.client_id' => null]);
        $this->get('/admin/login')->assertOk()->assertDontSee('Sign in with Google');
        $this->get('/admin/auth/google')->assertNotFound();
    }
}
