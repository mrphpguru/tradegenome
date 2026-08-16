<?php

namespace App\Domain\MarketData\Time;

use Carbon\CarbonImmutable;

/**
 * The one place any market-aware read asks "what instant am I looking at?".
 *
 * There is deliberately ONE implementation rather than a LiveClock / ReplayClock pair. Separate
 * clock classes are how a system ends up with several notions of "now" that drift: a consumer wired
 * to the wrong one keeps working and silently answers from the wrong time. Here the context decides,
 * so a consumer cannot be wired to the wrong clock — there is only this one.
 *
 * LIVE is the only branch permitted to read the wall clock, and it does so explicitly and visibly.
 * REPLAY returns the stored cursor and nothing else. With no context bound at all, this throws —
 * see MarketContextBinding for why there is no third answer.
 */
final class MarketClock
{
    public function __construct(private readonly MarketContextBinding $binding) {}

    /**
     * The market instant, always UTC.
     *
     * @throws Exceptions\MarketContextBindingException when no context is bound
     */
    public function instant(): CarbonImmutable
    {
        $context = $this->binding->current();

        return match ($context->mode) {
            // The wall clock is reachable from exactly this line in the replay-aware layer, and
            // only when the context has explicitly declared itself LIVE.
            ContextMode::Live => CarbonImmutable::now('UTC'),
            ContextMode::Replay => $context->cursor(),
        };
    }

    public function mode(): ContextMode
    {
        return $this->binding->current()->mode;
    }

    public function isReplay(): bool
    {
        return $this->binding->current()->isReplay();
    }
}
