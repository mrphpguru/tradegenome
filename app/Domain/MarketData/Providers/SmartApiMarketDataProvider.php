<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiAuthenticator;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Services\InstrumentResolver;
use Carbon\CarbonImmutable;

/**
 * Historical candles from Angel One SmartAPI (getCandleData) — the live source behind
 * the MFE/MAE seam. SmartAPI-pinned on purpose: it resolves a SmartAPI instrument token
 * (source='smartapi') and reuses a SmartAPI session, independent of
 * config('brokerfeed.default') (which may select Kotak for the execution feed — that is
 * why it does NOT go through BrokerFeedManager, whose provider() follows global config).
 *
 * Returns [] on any miss (unresolved instrument, no data) so MFE/MAE degrades to null and
 * never errors. Requires the Historical Data tier on the SmartAPI key — verify with
 * `php artisan smartapi:probe-candles`. Bound only when config('marketdata.candle.provider')='smartapi'.
 */
final class SmartApiMarketDataProvider implements MarketDataProvider
{
    public function __construct(
        private readonly InstrumentResolver $resolver,
        private readonly SmartApiClient $client,
        private readonly BrokerSessionRepository $sessions,
        private readonly SmartApiAuthenticator $authenticator,
    ) {}

    public function getCandles(
        MarketInstrument $instrument,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        $row = $this->resolver->resolveInstrument($instrument->symbol, $instrument->market, $from, 'smartapi');
        if ($row === null) {
            return [];
        }

        $rows = $this->client->getCandleData(
            $this->jwt(),
            (string) $row->exchange,
            (string) $row->instrument_token,
            $this->interval($timeframe),
            $from->format('Y-m-d H:i'),
            $to->format('Y-m-d H:i'),
        );

        return $this->toCandles($rows);
    }

    /**
     * Reuse-or-reauthenticate a SmartAPI session, pinned to BrokerProvider::SmartApi.
     * The user whose session fetches this (global) market data is configured —
     * single-tenant, so it's the broker-account owner.
     */
    private function jwt(): string
    {
        $userId = (int) config('marketdata.candle.smartapi_user_id', 0);
        $model = $this->sessions->current($userId, BrokerProvider::SmartApi);

        if ($model !== null && $model->isFresh()) {
            return (string) $model->jwt_token;
        }

        $data = $model?->refresh_token !== null
            ? $this->authenticator->refresh($userId)
            : $this->authenticator->authenticate($userId);

        return $data->jwtToken;
    }

    private function interval(Timeframe $timeframe): string
    {
        return match ($timeframe) {
            Timeframe::M1  => 'ONE_MINUTE',
            Timeframe::M3  => 'THREE_MINUTE',
            Timeframe::M5  => 'FIVE_MINUTE',
            Timeframe::M15 => 'FIFTEEN_MINUTE',
            Timeframe::M30 => 'THIRTY_MINUTE',
            Timeframe::H1, Timeframe::H4 => 'ONE_HOUR', // SmartAPI has no 4h bar — coarsen to 1h
            Timeframe::D1  => 'ONE_DAY',
        };
    }

    /**
     * SmartAPI rows are [timestamp, open, high, low, close, volume], ascending by time.
     * getCandleData carries no open interest, so openInterest stays null.
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @return array<int, Candle>
     */
    private function toCandles(array $rows): array
    {
        $candles = [];
        foreach ($rows as $r) {
            if (! is_array($r) || count($r) < 5) {
                continue;
            }
            $candles[] = new Candle(
                timestamp: CarbonImmutable::parse((string) $r[0]),
                open: $this->num($r[1]),
                high: $this->num($r[2]),
                low: $this->num($r[3]),
                close: $this->num($r[4]),
                volume: array_key_exists(5, $r) ? $this->num($r[5]) : null,
            );
        }

        return $candles;
    }

    private function num(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : '0';
    }
}
