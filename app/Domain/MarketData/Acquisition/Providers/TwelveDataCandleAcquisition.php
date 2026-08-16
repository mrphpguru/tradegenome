<?php

namespace App\Domain\MarketData\Acquisition\Providers;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Routing\ReportsAuthState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Twelve Data as a candle source — a GLOBAL DATA VENDOR, not a broker.
 *
 * It exists to prove the acquisition port already accommodates a source that shares nothing with an
 * Indian broker:
 *
 *   - IDENTIFIER: a plain symbol (`AAPL`, `EUR/USD`, `BTC/USD`) with the venue as a SEPARATE
 *     `exchange` parameter — no token anywhere. Read from provider_instrument_map, never built here.
 *   - ASSET CLASSES: forex, US equities and crypto through one endpoint. Forex and crypto carry no
 *     volume at all, which is absence rather than zero and is stored as null.
 *   - AUTH: a plain API key. No session, no daily login, nothing to lapse.
 *   - METERING: credits, not requests — one /time_series call spends one credit for up to
 *     max_bars_per_request bars, so paging is a COST decision, not just a size one.
 *   - TIME: UTC natively, because the request asks for it.
 *
 * None of that reaches the engine, which sees the same normalized UTC bars every other source
 * returns. Verified live 2026-08-06 for all three asset classes.
 */
final class TwelveDataCandleAcquisition implements CandleAcquisition, ReportsAuthState
{
    /** Canonical granularity → Twelve Data interval. Absent = this source cannot serve it. */
    private const INTERVAL = [
        'm1' => '1min', 'm5' => '5min', 'm15' => '15min', 'm30' => '30min',
        'h1' => '1h', 'h4' => '4h', 'd1' => '1day',
    ];

    /** Used only if the provider declares no bars-per-request cap of its own. */
    private const FALLBACK_MAX_BARS = 5000;

    private float $lastRequestAt = 0.0;

    public function __construct(private readonly ProviderLimitRegistry $limits) {}

    public function provider(): string
    {
        return 'twelvedata';
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return isset(self::INTERVAL[$granularity->value])
            && $this->apiKey() !== null
            && $this->mapping($instrument) !== null;
    }

    public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
    {
        $mapping = $this->mapping($instrument);
        $interval = self::INTERVAL[$granularity->value] ?? null;
        $key = $this->apiKey();

        if ($mapping === null || $interval === null || $key === null) {
            return [];
        }

        $this->pace();

        $response = Http::baseUrl((string) config('services.twelvedata.base_url', 'https://api.twelvedata.com'))
            ->timeout(20)
            ->get('/time_series', array_filter([
                'symbol' => $mapping->provider_symbol,
                // The venue is a separate parameter here, not part of the symbol. Sent only when
                // the mapping records one — an unqualified symbol is valid and common.
                'exchange' => $mapping->provider_segment ?: null,
                'interval' => $interval,
                'start_date' => $window->from->utc()->format('Y-m-d H:i:s'),
                'end_date' => $window->to->utc()->format('Y-m-d H:i:s'),
                'outputsize' => $this->maxBars(),
                'order' => 'ASC',
                // Ask for UTC rather than converting on the way back. The vendor knows each venue's
                // local time; we would be re-deriving it, and an equity quoted in America/New_York
                // is exactly where that guess goes wrong twice a year.
                'timezone' => 'UTC',
                'apikey' => $key,
            ], fn ($v) => $v !== null && $v !== ''));

        if ($response->failed()) {
            return [];
        }

        $json = $response->json();
        if (! is_array($json) || ($json['status'] ?? null) === 'error') {
            return [];
        }

        $bars = [];
        foreach (($json['values'] ?? []) as $value) {
            if (! isset($value['datetime'], $value['close'])) {
                continue;
            }

            $ts = CarbonImmutable::parse((string) $value['datetime'], 'UTC');
            if ($ts->lessThan($window->from) || $ts->greaterThan($window->to)) {
                continue;
            }

            $bars[] = new Bar(
                ts: $ts,
                open: (float) ($value['open'] ?? $value['close']),
                high: (float) ($value['high'] ?? $value['close']),
                low: (float) ($value['low'] ?? $value['close']),
                close: (float) $value['close'],
                // Forex and crypto responses carry no volume field. That is "not reported", not
                // "nothing traded", so it stays null rather than becoming a fabricated zero.
                volume: isset($value['volume']) && is_numeric($value['volume']) ? (float) $value['volume'] : null,
                oi: null,   // no open interest on this endpoint for any asset class
            );
        }

        return $bars;
    }

    /** A missing key is the only thing this source can be certain about. */
    public function authState(): string
    {
        return $this->apiKey() === null ? 'FAILED' : 'OK';
    }

    private function apiKey(): ?string
    {
        $key = config('services.twelvedata.key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** Honours the declared credit model rather than a local constant. */
    private function maxBars(): int
    {
        return (int) $this->limits->for($this->provider())
            ->limit(LimitDimension::MaxBarsPerRequest, 'bars')
            ->valueOr(self::FALLBACK_MAX_BARS);
    }

    /**
     * Space requests under the declared per-minute credit allowance instead of discovering it by
     * being refused. Derived, not hardcoded: this source meters in credits per minute rather than a
     * request interval, so the interval is computed from the two declared figures and follows a
     * plan change automatically. Unknown allowance ⇒ no pacing, because inventing a delay would be
     * asserting a limit we have not established.
     */
    private function pace(): void
    {
        $perMinute = $this->limits->for($this->provider())->limit(LimitDimension::CreditsPerMinute, 'credits');
        $perRequest = $this->limits->for($this->provider())->limit(LimitDimension::CreditsPerRequest, 'credits');

        if (! $perMinute->isKnown() || (float) $perMinute->value <= 0) {
            $this->lastRequestAt = microtime(true);

            return;
        }

        $callsPerMinute = (float) $perMinute->value / max(1.0, (float) $perRequest->valueOr(1));
        $minIntervalUs = (60.0 / $callsPerMinute) * 1_000_000;

        $elapsedUs = (microtime(true) - $this->lastRequestAt) * 1_000_000;
        if ($this->lastRequestAt > 0.0 && $elapsedUs < $minIntervalUs) {
            usleep((int) ($minIntervalUs - $elapsedUs));
        }

        $this->lastRequestAt = microtime(true);
    }

    private function mapping(Instrument $instrument): ?object
    {
        return DB::table('provider_instrument_map')
            ->where('instrument_id', $instrument->id)
            ->where('provider', $this->provider())
            ->where('is_active', true)
            ->whereNotNull('provider_symbol')
            ->first(['provider_symbol', 'provider_segment']);
    }
}
