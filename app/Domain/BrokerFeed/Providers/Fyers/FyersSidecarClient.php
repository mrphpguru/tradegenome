<?php

namespace App\Domain\BrokerFeed\Providers\Fyers;

use App\Domain\BrokerFeed\Exceptions\BrokerFeedException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client to the isolated Fyers sidecar (own venv/port, sibling of the Kotak Neo one —
 * docs/KN-1_KOTAK_NEO_FEED.md). Unlike Kotak, Fyers's sidecar builds a fresh SDK client per request
 * from a stored token (no in-memory session to protect), so there is no single-session constraint
 * here — safe to call freely.
 */
final class FyersSidecarClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeout = 20,
    ) {}

    public function status(): array
    {
        return $this->unwrap($this->http()->get('/session/status'), 'status');
    }

    /**
     * Native whole-chain option snapshot — one call returns spot + every strike (with CE/PE
     * OI/LTP/volume), unlike Kotak/SmartAPI which need one quote call per leg. `timestamp` empty
     * string = current/nearest expiry (per the Fyers SDK docstring).
     *
     * @return array<string, mixed> raw Fyers response — {code, data: {optionsChain: [...], ...}, message, s}
     */
    public function optionChain(string $symbol, int $strikeCount, string $timestamp = ''): array
    {
        $response = $this->http()->get('/optionchain', [
            'symbol' => $symbol,
            'strikecount' => $strikeCount,
            'timestamp' => $timestamp,
        ]);

        return $this->unwrap($response, 'optionchain');
    }

    /**
     * Historical candles. Fyers identifies an instrument by an `EXCHANGE:SYMBOL` string — never a
     * numeric token — and `range_from`/`range_to` are exchange-local CALENDAR DATES, so the caller
     * hands whole days and filters the returned instants itself.
     *
     * Returns rows of `[epochSeconds, open, high, low, close, volume]`. The epoch is timezone-free,
     * which is why this source needs no timezone conversion on the way back — unlike SmartAPI,
     * whose response carries a local offset.
     *
     * @return array<string, mixed> raw sidecar response — {candles: [[ts,o,h,l,c,v], ...]}
     */
    public function history(string $symbol, string $resolution, string $rangeFrom, string $rangeTo): array
    {
        $response = $this->http()->get('/history', [
            'symbol' => $symbol,
            'resolution' => $resolution,
            'range_from' => $rangeFrom,
            'range_to' => $rangeTo,
        ]);

        return $this->unwrap($response, 'history');
    }

    /**
     * Quotes for up to 50 Fyers symbols in ONE request (EXCHANGE:SYMBOL). Price, bid/ask and volume only: Fyers' quote
     * carries no open interest, depth or circuit (its depth call has them, but one symbol per request — checked 27 Nov).
     *
     * @param  list<string>  $symbols
     * @return list<array<string, mixed>> rows of {n: symbol, s, v: {lp, bid, ask, volume, ...}}
     */
    public function quotes(array $symbols): array
    {
        $data = $this->unwrap($this->http()->get('/quotes', ['symbols' => implode(',', $symbols)]), 'quotes');
        if (($data['s'] ?? 'ok') !== 'ok') {
            throw new BrokerFeedException('Fyers quotes refused: '.($data['message'] ?? json_encode($data)));
        }

        return array_values((array) ($data['d'] ?? []));
    }

    /** Fyers' own open / closed per exchange segment now (the gateway's /market-status). */
    public function marketStatus(): array
    {
        return $this->unwrap($this->http()->get('/market-status'), 'market-status');
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withHeaders(['X-Sidecar-Key' => $this->secret])
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(Response $response, string $operation): array
    {
        if ($response->failed()) {
            $detail = $response->json('detail') ?? $response->body();

            throw new BrokerFeedException("Fyers sidecar {$operation} failed (HTTP {$response->status()}): {$detail}");
        }

        return (array) $response->json();
    }
}
