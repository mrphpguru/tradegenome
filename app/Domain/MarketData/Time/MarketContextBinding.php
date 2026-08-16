<?php

namespace App\Domain\MarketData\Time;

use App\Domain\MarketData\Time\Exceptions\MarketContextBindingException;
use App\Domain\MarketData\Time\Models\MarketContext;
use Carbon\CarbonImmutable;

/**
 * Which context the current request is operating under.
 *
 * Bound `scoped`, so one request has exactly one answer and every read model composed during that
 * request shares it. This is what makes "the chart and the option chain are looking at the same
 * instant" a structural guarantee rather than a convention each consumer has to remember.
 *
 * {@see current()} throws rather than returning null. That is the entire safety property of this
 * class: there is no value it can return that means "no context", so no caller can accidentally
 * treat the absence of a context as permission to use the wall clock.
 */
final class MarketContextBinding
{
    private ?MarketContext $context = null;

    public function bind(MarketContext $context): void
    {
        $this->context = $context;
    }

    /**
     * The LIVE composition root: declare that this request tracks the moving present.
     *
     * Deliberately UNSAVED. A live context carries no state worth persisting — its cursor is just
     * "now", recomputed on every read — so writing a row per request would be pure churn. Only
     * replay cursors are worth storing, because only they are worth returning to.
     *
     * This is the one sanctioned way to reach the wall clock, and it is explicit: a request that
     * has not said "I am live" cannot silently behave as though it had.
     */
    public function bindLive(string $universe = 'NSE_FO'): MarketContext
    {
        $live = new MarketContext([
            'mode' => ContextMode::Live,
            'cursor_utc' => CarbonImmutable::now('UTC'),
            'universe' => $universe,
            'version' => 1,
        ]);

        $this->bind($live);

        return $live;
    }

    public function clear(): void
    {
        $this->context = null;
    }

    public function isBound(): bool
    {
        return $this->context !== null;
    }

    /** @throws MarketContextBindingException when nothing has been bound */
    public function current(): MarketContext
    {
        return $this->context ?? throw MarketContextBindingException::notBound();
    }

    /** For surfaces that legitimately render differently with and without a context (e.g. a mode badge). */
    public function currentOrNull(): ?MarketContext
    {
        return $this->context;
    }
}
