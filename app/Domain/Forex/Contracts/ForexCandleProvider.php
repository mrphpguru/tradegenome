<?php

namespace App\Domain\Forex\Contracts;

use App\Domain\Dataset\DTOs\Bar;
use Carbon\CarbonImmutable;

/**
 * Provider port for the forex warehouse — one implementation per source (TwelveData, Yahoo
 * Finance, …), exactly as the Indian side has one per broker. The sync engine depends ONLY on
 * this interface and resolves an implementation through {@see \App\Domain\Forex\Services\ForexProviderRegistry}
 * by key — it never names a provider — so adding a source is "implement + register", with zero
 * change to the sync/command.
 *
 * Fetch-only (mirrors {@see \App\Domain\MarketData\Contracts\MarketDataProvider}): the provider
 * returns canonical {@see Bar} DTOs; {@see \App\Domain\Forex\Services\ForexCandleSync} remains the
 * single writer of `forex_candles`.
 */
interface ForexCandleProvider
{
    /** The provider key this adapter serves (matches config('forex.provider') / --provider). */
    public function provider(): string;

    /** Whether this source can serve the given symbol (e.g. is it in the vendor's catalog). */
    public function supports(string $symbol): bool;

    /**
     * Historical candles for [from, to], ascending by ts (UTC). Empty when unavailable — never an
     * error — so a caller can fail over to the next provider.
     *
     * @return array<int, Bar>
     */
    public function candles(string $symbol, string $interval, CarbonImmutable $from, CarbonImmutable $to): array;
}
