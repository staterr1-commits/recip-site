<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for every web response.
 *
 * Content-Security-Policy: everything from this site only. Inline style
 * attributes are allowed (the recipe placeholder colours), inline scripts are
 * not; JSON-LD blocks are data, not scripts, and are not affected.
 * Google AdSense is NOT allowed: its sources are added only when
 * macfood.adsense_allowed is true (a separate decision of the owner).
 * When the Vite dev server runs (public/hot), its origin is allowed so local
 * development keeps working; production builds never have that file.
 * HSTS only for HTTPS requests in production.
 * Cross-Origin-Resource-Policy: other sites cannot embed our resources.
 * X-Powered-By is removed (no PHP version disclosure).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = $response->headers;
        $headers->set('Content-Security-Policy', self::contentSecurityPolicy());
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        // No server or framework versions in responses (OWASP ASVS: information disclosure).
        // PHP adds X-Powered-By itself when expose_php is on; remove it here too.
        $headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        // Staging / not yet indexable: tell crawlers on every response,
        // also for files and error pages (meta tags only cover HTML).
        if (config('macfood.indexable') !== true) {
            $headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        if ($request->isSecure() && app()->environment('production')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    public static function contentSecurityPolicy(): string
    {
        $script = ["'self'"];
        $style = ["'self'"];
        $img = ["'self'", 'data:'];
        $connect = ["'self'"];
        $frame = ["'none'"];

        $dev = self::viteDevServer();
        if ($dev !== null) {
            $ws = preg_replace('/^http/', 'ws', $dev);
            array_push($script, $dev);
            array_push($style, $dev);
            array_push($connect, $dev, $ws);
        }

        if (config('macfood.adsense_allowed') === true) {
            array_push($script, 'https://pagead2.googlesyndication.com', 'https://*.googlesyndication.com', 'https://*.doubleclick.net', 'https://*.google.com');
            array_push($img, 'https:');
            array_push($connect, 'https://*.googlesyndication.com', 'https://*.doubleclick.net', 'https://*.google.com');
            $frame = ['https://*.googlesyndication.com', 'https://*.doubleclick.net', 'https://*.google.com'];
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $script),
            'style-src '.implode(' ', $style),
            "style-src-attr 'unsafe-inline'",
            'img-src '.implode(' ', $img),
            "font-src 'self'",
            'connect-src '.implode(' ', $connect),
            'frame-src '.implode(' ', $frame),
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }

    private static function viteDevServer(): ?string
    {
        $hot = public_path('hot');
        if (! is_file($hot)) {
            return null;
        }
        $url = rtrim(trim((string) file_get_contents($hot)), '/');

        return preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#', $url) === 1 ? $url : null;
    }
}
