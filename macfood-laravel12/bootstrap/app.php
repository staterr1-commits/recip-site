<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Http\HostGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so that error pages (also for unknown URLs) get the headers too.
        $middleware->append(SecurityHeaders::class);
        // Only the site's own domain is answered (Host header attack); not
        // enforced in local development and tests (TrustHosts skips them).
        $middleware->trustHosts(at: fn () => HostGuard::patterns(), subdomains: false);
        $middleware->alias(['admin' => EnsureAdmin::class]);
        // Check the administrator before route-model binding, so that a
        // non-admin cannot probe record ids (403 for all, never 404).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsureAdmin::class,
        );
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
