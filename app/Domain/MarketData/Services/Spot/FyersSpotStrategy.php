<?php

namespace App\Domain\MarketData\Services\Spot;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\MarketData\Contracts\SpotQuoteStrategy;

/**
 * Spot via Fyers. Fyers has no light quote endpoint — its sidecar exposes `/optionchain`, whose
 * response carries the underlying's own reference row alongside the strikes. That makes this the
 * heaviest of the three strategies, which is exactly why it sits BELOW SmartAPI in the default
 * order: it only runs when the cheap path has already failed.
 *
 * When Fyers is the capture provider the cost is zero anyway — FyersChainCaptureProvider already
 * has the spot from its own atomic chain call and primes the resolver with it, so this strategy is
 * never reached for that underlying in that cycle.
 */
final class FyersSpotStrategy implements SpotQuoteStrategy
{
    public function __construct(private readonly FyersSidecarClient $client) {}

    public function provider(): string
    {
        return 'fyers';
    }

    /** Only the underlyings with a configured Fyers symbol, and only where a cash index exists. */
    public function supports(string $canonicalSegment): bool
    {
        return in_array($canonicalSegment, ['nse_fo', 'bse_fo'], true);
    }

    public function spotFor(string $underlying, string $canonicalSegment): ?float
    {
        $symbol = (string) config("fyers.chain_capture.underlyings.{$underlying}", '');
        if ($symbol === '') {
            return null;
        }

        try {
            // Smallest legal strike window — we want the underlying's reference row, not the board.
            $raw = $this->client->optionChain($symbol, 1);
        } catch (\Throwable) {
            return null;
        }

        foreach ((array) (($raw['data'] ?? [])['optionsChain'] ?? []) as $row) {
            $type = strtoupper((string) ($row['option_type'] ?? ''));
            if ($type === 'CE' || $type === 'PE') {
                continue;   // a strike leg, not the underlying's own row
            }
            $ltp = isset($row['ltp']) ? (float) $row['ltp'] : null;

            return ($ltp !== null && $ltp > 0) ? $ltp : null;
        }

        return null;
    }
}
