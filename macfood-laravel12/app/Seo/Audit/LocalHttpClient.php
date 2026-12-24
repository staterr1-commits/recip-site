<?php

namespace App\Seo\Audit;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Renders a URL of this site through the application's own HTTP kernel.
 * Nothing is sent over the network: a URL of any other host is refused.
 *
 * Sessions are kept in memory while the auditor renders pages, so that a
 * visit never writes a session row.
 */
final class LocalHttpClient
{
    /**
     * Request attribute of a page the auditor renders in-process. Only code
     * can set request attributes (never a visitor), so rate limits can let
     * these renders through.
     */
    public const INTERNAL_ATTRIBUTE = 'macfood.seo_audit_render';

    private ?array $saved = null;

    public function __construct(private readonly Application $app) {}

    public static function siteHost(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    public static function isLocal(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($scheme, ['http', 'https'], true) && $host !== '' && $host === self::siteHost();
    }

    /**
     * Sessions in memory, remember the current request.
     */
    public function open(): void
    {
        if ($this->saved !== null) {
            return;
        }
        $this->saved = [
            'session' => config('session.driver'),
            'request' => $this->app->bound('request') ? $this->app->make('request') : null,
        ];
        config()->set('session.driver', 'array');
        $this->forgetSession();
    }

    /**
     * Restores the session driver and the request from before open().
     */
    public function close(): void
    {
        if ($this->saved === null) {
            return;
        }
        config()->set('session.driver', $this->saved['session']);
        $this->forgetSession();
        if ($this->saved['request'] !== null) {
            $this->app->instance('request', $this->saved['request']);
        }
        $this->saved = null;
    }

    public function get(string $url): LocalResponse
    {
        if (! self::isLocal($url)) {
            throw new InvalidArgumentException('Not a URL of this site (no external requests): '.$url);
        }
        $this->open();

        $kernel = $this->app->make(Kernel::class);
        $request = Request::create($url, 'GET', server: ['HTTP_ACCEPT' => 'text/html,application/xml;q=0.9,*/*;q=0.8']);
        $request->attributes->set(self::INTERNAL_ATTRIBUTE, true);
        $response = $kernel->handle($request);
        $body = (string) $response->getContent();
        $kernel->terminate($request, $response);

        return new LocalResponse(
            $url,
            $response->getStatusCode(),
            (string) $response->headers->get('Content-Type', ''),
            (string) $response->headers->get('X-Robots-Tag', ''),
            $body,
        );
    }

    private function forgetSession(): void
    {
        if ($this->app->resolved('session')) {
            $this->app->make('session')->forgetDrivers();
        }
        $this->app->forgetInstance('session.store');
    }
}
