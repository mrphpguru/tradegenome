<?php

namespace App\Http\Middleware;

use App\Domain\MarketData\Time\ContextConductor;
use App\Domain\MarketData\Time\MarketContextBinding;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The LIVE composition root for web requests.
 *
 * Every web request must declare which market instant it is examining, because the layer below
 * refuses to guess. This middleware makes that declaration once, at the edge:
 *
 *   - a request carrying a replay context id binds THAT context;
 *   - every other request binds LIVE, explicitly.
 *
 * The asymmetry is deliberate. LIVE is the default because the overwhelming majority of the app is
 * live and it is a safe default: a live surface showing live data is correct. REPLAY is never a
 * default — it has to be asked for by id, so a replay can only ever be entered on purpose.
 *
 * The id is read from the session rather than only the query string. Livewire's update round-trips
 * POST to /livewire/update and carry no page query string, so a query-string-only mechanism would
 * silently drop back to LIVE on the first interaction — which is exactly the failure this whole
 * layer exists to prevent. Referer is deliberately NOT consulted: it is client-controlled and
 * absent often enough to be unreliable as the source of a correctness-critical value.
 */
final class EstablishMarketContext
{
    public const SESSION_KEY = 'market_context_id';

    public function __construct(
        private readonly MarketContextBinding $binding,
        private readonly ContextConductor $conductor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $contextId = $this->replayContextId($request);

        if ($contextId !== null) {
            try {
                $this->conductor->bind($contextId);

                return $next($request);
            } catch (\Throwable) {
                // The stored id no longer resolves (deleted context, wiped database). Falling back
                // to LIVE is correct here and is NOT a hidden clock fallback: there is no replay
                // cursor to honour, and the session pointer is cleared so the stale id cannot keep
                // resurfacing on later requests.
                $request->session()?->forget(self::SESSION_KEY);
            }
        }

        $this->binding->bindLive();

        return $next($request);
    }

    /** An explicit ?market_context= wins; otherwise whatever the session is pinned to. */
    private function replayContextId(Request $request): ?int
    {
        $fromQuery = $request->query('market_context');

        if (is_numeric($fromQuery)) {
            $request->session()?->put(self::SESSION_KEY, (int) $fromQuery);

            return (int) $fromQuery;
        }

        $stored = $request->session()?->get(self::SESSION_KEY);

        return is_numeric($stored) ? (int) $stored : null;
    }
}
