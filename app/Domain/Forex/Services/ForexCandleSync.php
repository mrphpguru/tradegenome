<?php

namespace App\Domain\Forex\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Forex\Models\ForexCandle;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The single writer of `forex_candles`. Resolves a provider through {@see ForexProviderRegistry}
 * (TwelveData, Yahoo, …) — it never names a source — and idempotently upserts the fetched bars on
 * the same identity key as the Indian warehouse (instrument, granularity, source, expiry, ts), so
 * re-running a window never duplicates. The bar's `source` is the provider's own key, so each
 * source's rows are self-identifying. Facts only.
 */
final class ForexCandleSync
{
    public function __construct(private readonly ForexProviderRegistry $registry) {}

    /** @return int bars upserted */
    public function sync(
        string $symbol,
        string $instrument,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?string $provider = null,
    ): int {
        $adapter = $provider !== null ? $this->registry->for($provider) : $this->registry->default();
        if ($adapter === null) {
            throw new InvalidArgumentException("Forex provider [{$provider}] is not registered.");
        }
        if (! $adapter->supports($symbol)) {
            return 0;
        }

        $count = 0;
        foreach ($adapter->candles($symbol, (string) config('forex.interval'), $from, $to) as $bar) {
            /** @var Bar $bar */
            ForexCandle::updateOrCreate(
                [
                    'instrument'      => $instrument,
                    'granularity'     => (string) config('forex.granularity'),
                    'source'          => $adapter->provider(),
                    'contract_expiry' => '',
                    'ts'              => $bar->ts,
                ],
                [
                    'segment' => (string) config('forex.segment'),
                    'open'    => $bar->open,
                    'high'    => $bar->high,
                    'low'     => $bar->low,
                    'close'   => $bar->close,
                    'volume'  => $bar->volume,
                    'oi'      => $bar->oi,
                ],
            );
            $count++;
        }

        return $count;
    }
}
