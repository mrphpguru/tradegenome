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
