<?php

namespace App\Domain\Validation\Strategy;

/**
 * A named indicator in a strategy ruleset (Validation context, Mode A): e.g. ema5 = ema of
 * close, period 5. Pure data; the IndicatorEngine computes the series.
 */
final readonly class IndicatorSpec
{
    public function __construct(
        public string $name,
        public string $fn,        // ema | sma | rsi | vwap | atr
        public string $input = 'close',
        public ?int $period = null,
    ) {}
}
