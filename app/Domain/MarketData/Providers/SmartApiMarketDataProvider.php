<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiSharedSession;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Services\InstrumentResolver;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Historical candles from Angel One SmartAPI (getCandleData) — the live source behind
 * the MFE/MAE seam. It runs its OWN SmartAPI login with the Historical Data app key
 * (config 'historical_api_key'): Angel ties historical-data entitlement to the session's
 * app key, so a feeds/trading session cannot read candles (verified 2026-06-12 — login +
 * fetch must both use the historical key). Bound as a singleton, so the jwt is memoized
 * for the life of the process → one login per run (e.g. a backfill over many trades).
 *
 * Resolves a source='smartapi' token, and returns [] on ANY miss (unresolved instrument,
 * auth/transport error, no data) so MFE/MAE degrades to null and never breaks a close or
 * a backfill. Bound only when config('marketdata.candle.provider')='smartapi'.
 *
 * getCandles() minute-buckets and memoizes in-process (singleton) so Market Detail's MSE /
 * Liquidity / Opportunity / chart polls share one historical round-trip per window. Backfill
 * paths use candlesForToken() which is intentionally uncached.
 */
final class SmartApiMarketDataProvider implements MarketDataProvider
{
    /**
     * SmartApi's historical endpoint speaks exchange-local time, not UTC. Every window handed to it
     * must be converted here — this class is the only place that knows the API's conventions.
     */
    private const EXCHANGE_TZ = 'Asia/Kolkata';

    private const PROVIDER = 'smartapi';

    /**
     * Fallbacks used ONLY when the provider has declared nothing for a dimension.
     *
     * These are this adapter's own conservative behaviour in the absence of policy — not the
     * provider's limits, which live in config/provider_limits.php. Keeping them apart matters: a
     * number buried in a class is invisible to anything that needs to plan spend against it, and
     * silently becomes the authority the moment someone reads it as one.
     */
    private const FALLBACK_MAX_ATTEMPTS = 4;

    private const FALLBACK_BACKOFF_BASE_MS = 500;

    private const FALLBACK_MIN_INTERVAL_MS = 350;

    /** Monotonic microtime of the last outbound historical request in this process. */
    private float $lastRequestAt = 0.0;

    private ?string $jwt = null;

    /** @var array<string, array<int, Candle>> process-lived memo (singleton provider) */
    private array $candleMemo = [];

    public function __construct(
        private readonly InstrumentResolver $resolver,
        private readonly SmartApiClient $client,
        private readonly SmartApiConfig $config,
        private readonly TotpGenerator $totp,
        // Capacity policy is declared data, read here rather than hardcoded, so the same figures
        // are visible to anything that plans against them.
        private readonly ProviderLimitRegistry $limits,
    ) {}

    public function getCandles(
        MarketInstrument $instrument,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        // Minute-bucket so MSE / LE / Opportunity / chart polls in the same minute share one fetch.
        // Process-lived memo only (this provider is a singleton) — Candle DTOs are not Cache-safe
        // across serialize/unserialize (Incomplete_Class), and candlesForToken stays uncached for
        // backfills. TTL config still caps how long a bucket is considered hot via the minute key.
        $from = $from->startOfMinute();
        $to = $to->startOfMinute();
        $memoKey = implode('|', [
            $instrument->symbol,
            $instrument->market->value,
            $from->toIso8601String(),
            $to->toIso8601String(),
            $timeframe->value,
        ]);

        if (array_key_exists($memoKey, $this->candleMemo)) {
            return $this->candleMemo[$memoKey];
        }

        try {
            // Resolve against the window END: for a commodity this selects the future that
            // is live at the moment being charted (a contract that expired earlier in the
            // window no longer serves history); for index/equity the reference is unused.
            $row = $this->resolver->resolveInstrument($instrument->symbol, $instrument->market, $to, 'smartapi');
            if ($row === null) {
                return $this->candleMemo[$memoKey] = [];
            }

            return $this->candleMemo[$memoKey] = $this->candlesForRow($row, $from, $to, $timeframe);
        } catch (Throwable $e) {
            // Degrade to "no data" — MFE/MAE stays null and is retried later, never errors.
            report($e);

            return $this->candleMemo[$memoKey] = [];
        }
    }

    /**
     * Candles for a known instrument-master row — the entry point for the price terminal,
     * which has already picked the instrument (so no symbol re-resolution). Unlike the
     * getCandles() seam this does NOT swallow errors: the terminal wants to surface
     * "couldn't load" to the user.
     *
     * @return array<int, Candle>
     */
    public function candlesForRow(
        InstrumentMaster $row,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        return $this->candlesForToken((string) $row->exchange, (string) $row->instrument_token, $from, $to, $timeframe);
    }

    /**
     * Candles by raw provider coordinates. The entry point for the canonical identity plane, where
     * an instrument's provider token comes from `provider_instrument_map` rather than from a scrip
     * master row — so the new acquisition path never has to touch `instrument_master`, which the
     * market domain model demotes to provider staging.
     *
     * Like candlesForRow this does NOT swallow errors: the caller decides whether a failure means
     * "try the next provider" or "surface it".
     *
     * @return array<int, Candle>
     */
    /**
     * Hold the outbound rate under the provider's cap by spacing requests, rather than discovering
     * the cap by being refused. Sleeps only when the previous request was too recent, so a caller
     * that is already slow pays nothing.
     */
    private function pace(): void
    {
        $minIntervalUs = $this->limits->for(self::PROVIDER)
            ->limit(LimitDimension::MinRequestIntervalMs)
            ->valueOr(self::FALLBACK_MIN_INTERVAL_MS) * 1000;

        $elapsedUs = (microtime(true) - $this->lastRequestAt) * 1_000_000;
        if ($this->lastRequestAt > 0.0 && $elapsedUs < $minIntervalUs) {
            usleep((int) ($minIntervalUs - $elapsedUs));
        }

        $this->lastRequestAt = microtime(true);
    }

    public function candlesForToken(
        string $exchange,
        string $token,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        // Resilient for long backfills: re-login once if the session jwt expires mid-run,
        // and back off + retry if SmartAPI rate-limits the request.
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->pace();

                return $this->toCandles($this->client->getCandleData(
                    $this->jwt(),
                    $exchange,
                    $token,
                    $this->interval($timeframe),
                    // SmartAPI reads fromdate/todate as EXCHANGE-LOCAL (IST) wall clock, so the
                    // window must be converted, not just formatted. Callers work in UTC — the
                    // canonical timebase — and formatting a UTC Carbon here shifted every request
                    // back 5h30m: today's session landed before the open and returned NOTHING,
                    // while long windows silently returned a stale, offset slice. Proven live:
                    // the same instant sent as UTC gave 0 candles, sent as IST gave 100.
                    $from->setTimezone(self::EXCHANGE_TZ)->format('Y-m-d H:i'),
                    $to->setTimezone(self::EXCHANGE_TZ)->format('Y-m-d H:i'),
                ));
            } catch (Throwable $e) {
                if ($attempt >= (int) $this->limits->for(self::PROVIDER)->limit(LimitDimension::RetryMaxAttempts)->valueOr(self::FALLBACK_MAX_ATTEMPTS)) {
                    throw $e;
                }
                if ($this->isAuthError($e)) {
                    $this->jwt = null; // force a fresh login on the next attempt (for every process)
                    app(SmartApiSharedSession::class)->forget((string) $this->config->historicalKey());
                    continue;
                }
                if ($this->isRateLimited($e)) {
                    $baseMs = $this->limits->for(self::PROVIDER)->limit(LimitDimension::RetryBackoffBaseMs)->valueOr(self::FALLBACK_BACKOFF_BASE_MS);
                    usleep((int) ($baseMs * 1000 * $attempt)); // linear backoff
                    continue;
                }
                throw $e;
            }
        }
    }

    private function isAuthError(Throwable $e): bool
    {
        return $this->messageContains($e, ['invalid token', 'token expired', 'session', 'unauthor', 'ab1010', 'http 401']);
    }

    private function isRateLimited(Throwable $e): bool
    {
        return $this->messageContains($e, ['access rate', 'exceeding', 'rate limit', 'too many', 'http 429', 'http 403', 'ab1004']);
    }

    /** @param string[] $needles */
    private function messageContains(Throwable $e, array $needles): bool
    {
        $message = strtolower($e->getMessage());
        foreach ($needles as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** Historical-app session jwt: one login shared by every process (SmartApiSharedSession), with the historical key. */
    private function jwt(): string
    {
        return $this->jwt ??= app(SmartApiSharedSession::class)->token((string) $this->config->historicalKey(),
            fn () => (string) ($this->client->loginByPassword($this->totp->generate($this->config->totpSecret),
                $this->config->historicalKey())['jwtToken'] ?? ''));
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
