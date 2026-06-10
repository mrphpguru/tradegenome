<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\ExternalQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * External quotes from TwelveData (https://twelvedata.com) for instruments Kotak
 * doesn't list — USD-INR and the Dollar Index. TwelveData's free catalog has no
 * real DXY, so "DXY" is a pseudo-symbol synthesized from its six official ICE
 * component pairs (which TwelveData does serve) via the published geometric
 * formula. All underlying symbols are fetched in one batch /quote call and cached
 * to stay inside the free-tier credit budget. No key → empty (rows show pending).
 */
final class TwelveDataQuoteProvider implements ExternalQuoteProvider
{
    private const CACHE_TTL = 300; // seconds — FX moves little for a glance tile; protects the credit budget

    /** Pseudo-symbol for the synthesized US Dollar Index. */
    private const DXY = 'DXY';

    /** ICE DXY formula: 50.14348112 × Π(pair ^ weight). */
    private const DXY_BASE = 50.14348112;

    private const DXY_COMPONENTS = [
        'EUR/USD' => -0.576,
        'USD/JPY' => 0.136,
        'GBP/USD' => -0.119,
        'USD/CAD' => 0.091,
        'USD/SEK' => 0.042,
        'USD/CHF' => 0.036,
    ];

    public function quotes(array $symbols): array
    {
        $key = config('services.twelvedata.key');
        if (empty($key) || $symbols === []) {
            return [];
        }

        // Expand DXY into its components; fetch every underlying symbol in one call.
        $rawSymbols = [];
        foreach ($symbols as $symbol) {
            if ($symbol === self::DXY) {
                $rawSymbols = array_merge($rawSymbols, array_keys(self::DXY_COMPONENTS));
            } else {
                $rawSymbols[] = $symbol;
            }
        }
        $rawSymbols = array_values(array_unique($rawSymbols));

        $rows = $this->fetchRaw($rawSymbols, (string) $key);

        $quotes = [];
        foreach ($symbols as $symbol) {
            $quote = $symbol === self::DXY
                ? $this->synthesizeDxy($rows)
                : $this->directQuote($symbol, $rows[$symbol] ?? null);

            if ($quote !== null) {
                $quotes[$symbol] = $quote;
            }
        }

        return $quotes;
    }

    /**
     * @param  array<int, string>  $rawSymbols
     * @return array<string, array<string, mixed>>  symbol => quote row (valid rows only)
     */
    private function fetchRaw(array $rawSymbols, string $key): array
    {
        $cacheKey = 'mc:fx:'.md5(implode(',', $rawSymbols));

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($rawSymbols, $key) {
            $response = Http::baseUrl((string) config('services.twelvedata.base_url'))
                ->timeout(10)
                ->get('/quote', ['symbol' => implode(',', $rawSymbols), 'apikey' => $key]);

            if ($response->failed()) {
                return [];
            }

            $rows = $this->unwrap($response->json(), $rawSymbols);

            // Keep only rows that actually carry a price.
            return array_filter($rows, fn ($row) => is_array($row)
                && ($row['status'] ?? null) !== 'error'
                && isset($row['close']));
        });
    }

    /** @param array<string, mixed>|null $row */
    private function directQuote(string $symbol, ?array $row): ?MarketQuote
    {
        if ($row === null) {
            return null;
        }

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

    /**
     * Synthesize the Dollar Index from its component pairs. Needs every component;
     * returns null if any is missing. Change is the difference between the index
     * computed from today's close vs each pair's previous_close.
     *
     * @param  array<string, array<string, mixed>>  $rows
     */
    private function synthesizeDxy(array $rows): ?MarketQuote
    {
        $now = self::DXY_BASE;
        $prev = self::DXY_BASE;

        foreach (self::DXY_COMPONENTS as $pair => $weight) {
            $row = $rows[$pair] ?? null;
            if ($row === null || ! isset($row['close'])) {
                return null;
            }
            $close = (float) $row['close'];
            $previous = (float) ($row['previous_close'] ?? $close);
            $now *= $close ** $weight;
            $prev *= $previous ** $weight;
        }

        $ltp = round($now, 3);
        $change = round($now - $prev, 3);

        return new MarketQuote(
            instrumentId: null,
            symbol: 'DXY',
            exchange: 'SYNTHETIC',
            token: 'DXY',
            ltp: $ltp,
            change: $change,
            pctChange: $prev > 0 ? round(($now - $prev) / $prev * 100, 2) : 0.0,
            open: 0.0,
            high: 0.0,
            low: 0.0,
            close: round($prev, 3),
            volume: 0.0,
            oi: 0.0,
            updatedAt: $rows['EUR/USD']['datetime'] ?? null,
        );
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
}
