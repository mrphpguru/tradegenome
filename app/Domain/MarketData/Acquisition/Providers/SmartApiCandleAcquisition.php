<?php

namespace App\Domain\MarketData\Acquisition\Providers;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use Illuminate\Support\Facades\DB;

/**
 * SmartAPI as a candle source.
 *
 * SmartAPI identifies an instrument by a NUMERIC TOKEN plus its own segment code, so that is what
 * this adapter reads from `provider_instrument_map`. Another source in the same registry may
 * identify the same canonical instrument by a symbol string or a currency pair — resolving the
 * identifier here, rather than in the engine, is what lets those coexist.
 *
 * Known demerit (mirrored in `provider_capabilities`): the candle endpoint carries no open
 * interest. OI arrives on the quote stream instead, which is why bars and quotes are separate
 * facts rather than one call.
 */
final class SmartApiCandleAcquisition implements CandleAcquisition
{
    public function __construct(private readonly SmartApiMarketDataProvider $smartApi) {}

    public function provider(): string
    {
        return 'smartapi';
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return Timeframe::tryFrom($granularity->value) !== null
            && $this->mapping($instrument) !== null;
    }

    public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
    {
        $mapping = $this->mapping($instrument);
        $timeframe = Timeframe::tryFrom($granularity->value);
        if ($mapping === null || $timeframe === null) {
            return [];
        }

        // The window stays UTC here; the provider converts to exchange-local itself, because the
        // venue's timezone is a property of the source, not of TradeGenome.
        $candles = $this->smartApi->candlesForToken(
            (string) $mapping->provider_segment,
            (string) $mapping->provider_token,
            $window->from,
            $window->to,
            $timeframe,
        );

        $bars = [];
        foreach ($candles as $candle) {
            $bars[] = new Bar(
                ts: $candle->timestamp->utc(),
                open: (float) $candle->open,
                high: (float) $candle->high,
                low: (float) $candle->low,
                close: (float) $candle->close,
                volume: $this->volume($candle->volume),
                oi: null,   // not on this endpoint — the quote poll supplies it
            );
        }

        return $bars;
    }

    private function mapping(Instrument $instrument): ?object
    {
        return DB::table('provider_instrument_map')
            ->where('instrument_id', $instrument->id)
            ->where('provider', $this->provider())
            ->where('is_active', true)
            ->whereNotNull('provider_token')
            ->first(['provider_token', 'provider_segment']);
    }

    /**
     * Provider volume is untrusted input: SmartAPI has returned NEGATIVE volumes, which a real
     * market cannot produce. Rejected to null rather than coerced to 0 — "unknown" and "nothing
     * traded" are different claims and only one of them is true.
     */
    private function volume(?string $raw): ?float
    {
        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        $value = (float) $raw;

        return ($value < 0 || $value > PHP_INT_MAX) ? null : $value;
    }
}
