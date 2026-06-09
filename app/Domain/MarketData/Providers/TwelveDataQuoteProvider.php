<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\ExternalQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * External quotes from TwelveData (https://twelvedata.com) for instruments Kotak
 * doesn't list — the Dollar Index (DXY) and USD-INR. Batched into one /quote call
 * and cached briefly to stay inside the free-tier credit budget regardless of how
 * fast the cockpit polls. No key → empty (the cockpit shows the row as pending).
 */
final class TwelveDataQuoteProvider implements ExternalQuoteProvider
{
    private const CACHE_TTL = 55; // seconds — below the 30s poll × 2 to coalesce calls

    public function quotes(array $symbols): array
    {
        $key = config('services.twelvedata.key');
        if (empty($key) || $symbols === []) {
            return [];
        }

        $cacheKey = 'mc:fx:'.md5(implode(',', $symbols));

        $rows = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($symbols, $key) {
            $response = Http::baseUrl((string) config('services.twelvedata.base_url'))
                ->timeout(10)
                ->get('/quote', ['symbol' => implode(',', $symbols), 'apikey' => $key]);

            if ($response->failed()) {
                return [];
            }

            return $this->unwrap($response->json(), $symbols);
        });

        $quotes = [];
        foreach ($rows as $symbol => $row) {
            if (($row['status'] ?? null) === 'error' || ! isset($row['close'])) {
                continue;
            }
            $quotes[$symbol] = $this->toQuote($symbol, $row);
        }

        return $quotes;
    }

    /**
     * TwelveData returns the quote object directly for one symbol, or keyed by symbol
     * for many. Normalize both to symbol => row.
     *
     * @param  array<string, mixed>  $json
     * @param  array<int, string>  $symbols
     * @return array<string, array<string, mixed>>
     */
    private function unwrap(array $json, array $symbols): array
    {
        if (count($symbols) === 1 && isset($json['close'])) {
            return [$symbols[0] => $json];
        }

        return $json;
    }

    /** @param array<string, mixed> $row */
    private function toQuote(string $symbol, array $row): MarketQuote
    {
        return new MarketQuote(
            instrumentId: null,
            symbol: (string) ($row['symbol'] ?? $symbol),
            exchange: 'TWELVEDATA',
            token: $symbol,
            ltp: (float) ($row['close'] ?? 0),
            change: (float) ($row['change'] ?? 0),
            pctChange: (float) ($row['percent_change'] ?? 0),
            open: (float) ($row['open'] ?? 0),
            high: (float) ($row['high'] ?? 0),
            low: (float) ($row['low'] ?? 0),
            close: (float) ($row['previous_close'] ?? 0),
            volume: (float) ($row['volume'] ?? 0),
            oi: 0.0,
            updatedAt: $row['datetime'] ?? null,
        );
    }
}
