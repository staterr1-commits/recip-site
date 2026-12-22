<?php

namespace Tests\Feature\Foundation;

use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/**
 * OWASP ASVS level 1 baseline for every public response: no version
 * disclosure, resources not embeddable by other sites. (CSRF is switched off
 * by Laravel inside PHPUnit; tests/e2e checks it against a running server.)
 */
class SecurityBaselineTest extends TestCase
{
    use ResetsDatabase;

    public function test_responses_disclose_no_versions_and_block_cross_origin_embedding(): void
    {
        foreach (['/', '/search?q=bread', '/no-such-page'] as $url) {
            $response = $this->get($url);
            $this->assertFalse($response->headers->has('X-Powered-By'), $url);
            $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'), $url);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $url);
            $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'), $url);
        }
    }
}
