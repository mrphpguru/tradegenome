<?php

namespace App\Domain\MarketData\Ingestion\Services;

use App\Domain\MarketData\Ingestion\Contracts\SessionAuthority;
use App\Domain\MarketData\Ingestion\DTOs\IncomingCandle;

/**
 * Data Integrity Validator (Market Data v1 §5B). Rejects impossible/corrupt candles BEFORE they reach
 * the canonical warehouse. Returns a list of violation codes ([] = valid).
 *
 * Covers the checks that are decidable from a single candle:
 *   - OHLC invariants (low ≤ open,close ≤ high; high ≥ low; prices > 0),
 *   - non-negative volume/OI,
 *   - out-of-session timestamps (via the injected SessionAuthority).
 *
 * Neighbour-dependent checks (jump-band vs prevClose, frozen-feed across minutes) belong to the
 * intraday sweep — they need history, not a single candle — and are intentionally not done here.
 */
final class CandleIntegrityValidator
{
    public function __construct(private readonly ?SessionAuthority $session = null) {}

    /** @return list<string> violation codes; empty means the candle is valid */
    public function validate(IncomingCandle $c): array
    {
        $violations = [];

        if ($c->high < $c->low) {
            $violations[] = 'high_below_low';
        }
        if ($c->open < $c->low || $c->open > $c->high) {
            $violations[] = 'open_out_of_range';
        }
        if ($c->close < $c->low || $c->close > $c->high) {
            $violations[] = 'close_out_of_range';
        }
        foreach (['open' => $c->open, 'high' => $c->high, 'low' => $c->low, 'close' => $c->close] as $f => $v) {
            if ($v <= 0.0) {
                $violations[] = $f.'_non_positive';
            }
        }
        if ($c->volume !== null && $c->volume < 0) {
            $violations[] = 'volume_negative';
        }
        if ($c->oi !== null && $c->oi < 0) {
            $violations[] = 'oi_negative';
        }
        if ($this->session !== null && ! $this->session->isWithinSession($c->exchange, $c->ts)) {
            $violations[] = 'out_of_session';
        }

        return $violations;
    }

    public function isValid(IncomingCandle $c): bool
    {
        return $this->validate($c) === [];
    }
}
