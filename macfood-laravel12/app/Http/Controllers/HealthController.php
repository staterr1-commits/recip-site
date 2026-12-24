<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * GET /health: is the site able to serve pages? Checks the database (a real
 * query), the cache store and the writable storage. 200 when all pass, 503
 * otherwise. The answer names only which check failed, never an error
 * message, host, path or version; details go to the log.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check('database', fn () => DB::selectOne('select 1 as ok') !== null && DB::table('migrations')->exists()),
            'cache' => $this->check('cache', function () {
                $key = 'health:'.Str::random(12);
                Cache::put($key, 'ok', 30);
                $ok = Cache::get($key) === 'ok';
                Cache::forget($key);

                return $ok;
            }),
            'storage' => $this->check('storage', fn () => is_writable(storage_path('framework/cache')) && is_writable(storage_path('logs'))),
        ];
        $ok = ! in_array('fail', $checks, true);

        return response()->json(['status' => $ok ? 'ok' : 'fail', 'checks' => $checks], $ok ? 200 : 503, [
            'Cache-Control' => 'no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** @param \Closure(): bool $probe */
    private function check(string $name, \Closure $probe): string
    {
        try {
            if ($probe()) {
                return 'ok';
            }
            Log::warning("health: {$name} check returned false");
        } catch (Throwable $e) {
            Log::error("health: {$name} check failed", ['exception' => $e::class]);
        }

        return 'fail';
    }
}
