<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Diagnostic middleware for routes that return a bare 500 with NOTHING in laravel.log.
 *
 * That signature — nginx records the 500, Laravel records no exception — means the request died
 * below the exception handler: a fatal (allowed memory exhausted, max execution time) or a
 * segfault. try/catch cannot see those, so this registers a shutdown handler that reads
 * error_get_last() after the request is over and writes the fatal out with the context needed to
 * tell resource exhaustion apart from a real bug: peak memory against the limit, and wall time
 * against max_execution_time.
 *
 * Added 2026-07-21 to catch the /admin/markets/{symbol} cockpit 500s, which reproduce only during
 * market hours. Remove once the cause is identified — this is instrumentation, not a fix.
 */
class CaptureFatalErrors
{
    /** Fatal types the shutdown handler can still observe. */
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

    public function handle(Request $request, Closure $next)
    {
        $started = microtime(true);

        // Resolve identity now, while the container is live. The shutdown handler runs after the
        // app is torn down (or after a memory-exhaustion fatal), where resolving 'auth' can itself
        // throw — which would mask the very fatal this is meant to record.
        $url = $request->fullUrl();
        $userId = optional($request->user())->id;

        register_shutdown_function(function () use ($url, $userId, $started) {
            $error = error_get_last();
            $elapsed = round(microtime(true) - $started, 2);
            $peakMb = round(memory_get_peak_usage(true) / 1048576, 1);

            $context = [
                'url' => $url,
                'user_id' => $userId,
                'elapsed_s' => $elapsed,
                'peak_memory_mb' => $peakMb,
                'memory_limit' => ini_get('memory_limit'),
                'max_execution_time' => ini_get('max_execution_time'),
            ];

            if ($error !== null && ($error['type'] & self::FATAL)) {
                Log::error('cockpit-diagnostic: FATAL — '.$error['message'], $context + [
                    'file' => $error['file'],
                    'line' => $error['line'],
                    'type' => $error['type'],
                ]);

                return;
            }

            // No fatal, but the request was expensive enough to be the suspect. Logged at warning
            // so a slow-but-successful render still tells us how close to the limits it ran.
            if ($elapsed > 5 || $peakMb > 128) {
                Log::warning('cockpit-diagnostic: expensive request', $context);
            }
        });

        return $next($request);
    }
}
