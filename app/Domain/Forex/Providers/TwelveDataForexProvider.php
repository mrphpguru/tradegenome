<?php

namespace App\Domain\Forex\Providers;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Forex\Contracts\ForexCandleProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * TwelveData adapter for the forex warehouse — historical candles from /time_series (the existing
 * {@see \App\Domain\MarketData\Providers\TwelveDataQuoteProvider} only does /quote — left
 * untouched). Returns canonical {@see Bar} DTOs (UTC), so the forex store reuses the same bar
 * shape as the Indian warehouse.
 *
 * TwelveData caps a request at 5000 bars, so a multi-day 1-min window is paged into ≤3-day
 * sub-windows (~4,320 one-min bars < 5000). Overlaps are harmless — the writer upserts on the
 * identity key. No key, or an error/empty response, yields [] (caller treats as "not available").
 */
final class TwelveDataForexProvider implements ForexCandleProvider
{
    private const MAX_BARS = 5000;

    public function provider(): string
    {
        return 'twelvedata';
    }

    public function supports(string $symbol): bool
    {
        // TwelveData serves the pairs we configure; a bad symbol simply returns an empty window.
        return $symbol !== '';
    }

    /** @return array<int, Bar> ascending by ts */
    public function candles(string $symbol, string $interval, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $key = config('services.twelvedata.key');
        if (empty($key) || $from->greaterThanOrEqualTo($to)) {
            return [];
        }

        $bars = [];
        foreach ($this->windows($from, $to) as [$start, $end]) {
            $response = Http::baseUrl((string) config('services.twelvedata.base_url'))
                ->timeout(15)
                ->get('/time_series', [
                    'symbol'     => $symbol,
                    'interval'   => $interval,
                    'start_date' => $start->format('Y-m-d H:i:s'),
                    'end_date'   => $end->format('Y-m-d H:i:s'),
                    'outputsize' => self::MAX_BARS,
                    'order'      => 'ASC',
                    'timezone'   => 'UTC',
                    'apikey'     => $key,
                ]);

            if ($response->failed()) {
                continue;
            }

            $json = $response->json();
            if (! is_array($json) || ($json['status'] ?? null) === 'error') {
                continue;
            }

            foreach ($json['values'] ?? [] as $value) {
                if (! isset($value['datetime'], $value['close'])) {
                    continue;
                }
                $bars[] = new Bar(
                    ts: CarbonImmutable::parse($value['datetime'], 'UTC'),
                    open: (float) ($value['open'] ?? $value['close']),
                    high: (float) ($value['high'] ?? $value['close']),
                    low: (float) ($value['low'] ?? $value['close']),
                    close: (float) $value['close'],
                    volume: isset($value['volume']) ? (float) $value['volume'] : null,
                    oi: null,
                );
            }
        }

        return $bars;
    }

    /**
     * Split [from, to] into ≤3-day windows so a 1-min request stays under the 5000-bar cap.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function windows(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $windows = [];
        $start = $from;
        do {
            $end = $start->addDays(3)->greaterThan($to) ? $to : $start->addDays(3);
            $windows[] = [$start, $end];
            $start = $end;
        } while ($start->lessThan($to));

        return $windows;
    }
}
