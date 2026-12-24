<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Sign-in to the admin area with Google. Nobody registers here: a Google
 * account opens the admin area only when its verified address belongs to an
 * existing administrator (created with `php artisan admin:owner`). The first
 * sign-in binds that Google account's id to the user; after that only the
 * same Google account is accepted for that user.
 */
class GoogleAuthController extends Controller
{
    public static function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function redirect(): SymfonyRedirect
    {
        abort_unless(self::configured(), 404);

        return Socialite::driver('google')
            ->scopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::configured(), 404);
        if ($request->filled('error')) {
            return $this->refuse('Google sign-in was cancelled.');
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            Log::warning('Google sign-in failed', ['error' => $e::class]);

            return $this->refuse('Google sign-in could not be completed. Please try again.');
        }

        $raw = (array) ($google->user ?? []);
        $verified = ($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true
            || in_array($raw['email_verified'] ?? null, ['true', 1], true);
        $email = mb_strtolower(trim((string) $google->getEmail()));
        $googleId = (string) $google->getId();
        if (! $verified || $email === '' || $googleId === '') {
            return $this->refuse('This Google account has no verified email address.');
        }

        $user = User::query()->where('is_admin', true)->whereRaw('lower(email) = ?', [$email])->first();
        if ($user === null || ($user->google_id !== null && ! hash_equals($user->google_id, $googleId))) {
            return $this->refuse('This Google account is not an administrator of MacFood.');
        }
        if ($user->google_id === null) {
            $user->forceFill(['google_id' => $googleId, 'email_verified_at' => $user->email_verified_at ?? now()])->save();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    private function refuse(string $message): RedirectResponse
    {
        return redirect()->route('admin.login')->withErrors(['google' => $message]);
    }
}
