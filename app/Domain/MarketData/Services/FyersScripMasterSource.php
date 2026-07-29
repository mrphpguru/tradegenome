<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Exceptions\MarketDataException;
use Generator;
use Illuminate\Support\Facades\Http;

/**
 * Fyers instrument universe, from their PUBLIC symbol masters.
 *
 * Unlike Kotak (whose CSV URLs come from an authenticated sidecar call) and SmartAPI (one big JSON
 * behind a login), Fyers publishes a per-segment JSON master at a fixed public URL. No session, no
 * key — so this source works even when the trading connection does not, which matters here because
 * Fyers spent weeks 403-ing every authenticated endpoint from this host.
 *
 * The response is an OBJECT keyed by symbol, not a list, and each file is 8-79 MB. It is streamed
 * to a temp file and decoded once per segment rather than held five times over in memory.
 *
 * Verified live from production 2026-07-29: all five segments return 200.
 */
final class FyersScripMasterSource
{
    public const SOURCE = 'fyers';

    /** Public master per segment → the exchange code we store on the row. */
    public const SEGMENTS = [
        'NSE_CM' => 'NSE',
        'NSE_FO' => 'NFO',
        'BSE_CM' => 'BSE',
        'BSE_FO' => 'BFO',
        'MCX_COM' => 'MCX',
    ];

    /**
     * Fyers `exInstType` → the instrument_type vocabulary already used by the other providers.
     * Confirmed against the live masters (2026-07-29): NSE_FO carries 11/13/14/15, MCX_COM carries
     * 11/14/30/31, NSE_CM carries 0/2/5/6/9 for cash series.
     *
     * Sharing the vocabulary is deliberate: instrument_master is provider STAGING, but
     * FuturesIdentityRegistrar resolves a provider's contract by instrument_type, so a Fyers row
     * that spelled its own type would simply never be found.
     */
    private const INSTRUMENT_TYPES = [
        11 => 'FUTIDX',
        13 => 'FUTSTK',
        14 => 'OPTIDX',
        15 => 'OPTSTK',
        30 => 'FUTCOM',
        31 => 'OPTFUT',
    ];

    public function __construct(private readonly int $timeout = 180) {}

    /**
     * Normalised rows for the requested segments, yielded one at a time.
     *
     * @param  array<int, string>|null  $segments  keys of self::SEGMENTS; null = all
     * @return Generator<int, array<string, mixed>>
     */
    public function fetch(?array $segments = null): Generator
    {
        $wanted = $segments ?? array_keys(self::SEGMENTS);

        foreach ($wanted as $segment) {
            $exchange = self::SEGMENTS[$segment] ?? null;
            if ($exchange === null) {
                continue;
            }

            foreach ($this->segmentRows($segment, $exchange) as $row) {
                yield $row;
            }
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function segmentRows(string $segment, string $exchange): Generator
    {
        $url = "https://public.fyers.in/sym_details/{$segment}_sym_master.json";

        // Streamed to disk: these files reach 79 MB and decoding from a string would hold the raw
        // JSON and the decoded array simultaneously.
        $path = tempnam(sys_get_temp_dir(), 'fyers-sym-');

        try {
            $response = Http::timeout($this->timeout)->sink($path)->get($url);

            if ($response->failed()) {
                throw new MarketDataException("Fyers symbol master {$segment} failed (HTTP {$response->status()}).");
            }

            $decoded = json_decode((string) file_get_contents($path), true);

            if (! is_array($decoded)) {
                throw new MarketDataException("Fyers symbol master {$segment} was not valid JSON.");
            }

            foreach ($decoded as $symbol => $row) {
                if (! is_array($row) || ! isset($row['fyToken'])) {
                    continue;
                }
                yield $this->normalise((string) $symbol, $row, $exchange);
            }
        } finally {
            @unlink($path);
        }
    }

    /** @param array<string, mixed> $row */
    private function normalise(string $symbol, array $row, string $exchange): array
    {
        $optType = (string) ($row['optType'] ?? '');
        $strike = (float) ($row['strikePrice'] ?? -1);

        return [
            'exchange' => $exchange,
            'token' => (string) $row['fyToken'],
            'symbol' => $symbol,                                  // "NSE:NIFTY26AUGFUT" — the API's own id
            'name' => (string) ($row['underSym'] ?? ''),          // the underlying, e.g. NIFTY
            'instrument_type' => $this->instrumentType($row, $exchange),
            'expiry' => $this->expiry($row),
            // Fyers uses -1 for "not an option" rather than null.
            'strike' => $strike >= 0 ? $strike : null,
            'option_type' => in_array($optType, ['CE', 'PE'], true) ? $optType : null,
            'lot_size' => (int) ($row['minLotSize'] ?? 0) ?: null,
            'tick_size' => isset($row['tickSize']) ? (float) $row['tickSize'] : null,
            'meta' => [
                'ex_token' => $row['exToken'] ?? null,
                'ex_series' => $row['exSeries'] ?? null,
                'details' => $row['symDetails'] ?? null,
                'trading_session' => $row['tradingSession'] ?? null,
            ],
        ];
    }

    /** @param array<string, mixed> $row */
    private function instrumentType(array $row, string $exchange): ?string
    {
        $code = (int) ($row['exInstType'] ?? -1);

        if (isset(self::INSTRUMENT_TYPES[$code])) {
            return self::INSTRUMENT_TYPES[$code];
        }

        // Cash segments carry a series (EQ, BE, …) rather than a derivative type.
        $series = (string) ($row['exSeries'] ?? '');

        return in_array($exchange, ['NSE', 'BSE'], true) && $series !== '' && $series !== 'XX'
            ? $series
            : null;
    }

    /** Fyers reports expiry as a unix timestamp string; cash rows carry 0 or -1. */
    private function expiry(array $row): ?string
    {
        $raw = (int) ($row['expiryDate'] ?? 0);

        return $raw > 0 ? date('Y-m-d', $raw) : null;
    }
}
