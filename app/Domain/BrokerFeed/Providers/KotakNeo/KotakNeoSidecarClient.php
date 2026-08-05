<?php

namespace App\Domain\BrokerFeed\Providers\KotakNeo;

use App\Domain\BrokerFeed\Exceptions\BrokerFeedException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client to the Python Kotak Neo sidecar. The sidecar holds the live
 * SDK session and returns our stable JSON contract; this class never sees raw
 * Kotak fields. Every call carries the shared secret so only Laravel can reach
 * the sidecar.
 */
final class KotakNeoSidecarClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret,
        private readonly int $timeout = 20,
    ) {}

    public function login(?string $totp): array
    {
        return $this->unwrap($this->http()->post('/session/login', ['totp' => $totp]), 'login');
    }

    public function status(): array
    {
        // Status is a liveness probe for UI gates (Market Watch). Keep it tight so a dead /
        // misbound port cannot stall the page for the full quotes timeout (default 20s).
        return $this->unwrap(
            $this->http()->timeout(1)->connectTimeout(0.5)->get('/session/status'),
            'status',
        );
    }

    public function logout(): void
    {
        $this->http()->post('/session/logout');
    }

    /**
     * @return array<int, array<string, mixed>> clean position rows
     */
    public function positions(): array
    {
        $data = $this->unwrap($this->http()->get('/positions'), 'positions');

        return array_values((array) ($data['positions'] ?? []));
    }

    /**
     * @return array<int, array<string, mixed>> clean trade rows
     */
    public function tradebook(): array
    {
        $data = $this->unwrap($this->http()->get('/tradebook'), 'tradebook');

        return array_values((array) ($data['trades'] ?? []));
    }

    /**
     * Per-segment scrip-master CSV download URLs from Kotak (the CSVs themselves are
     * public; only this paths call needs the Kotak session held by the sidecar).
     *
     * @return array<int, string>
     */
    public function scripMasterPaths(): array
    {
        $data = $this->unwrap($this->http()->timeout(60)->get('/scripmaster'), 'scripmaster');

        return array_values((array) ($data['filesPaths'] ?? []));
    }

    /**
     * Live/last-traded quotes for instruments (each ['exchange_segment' => ..,
     * 'instrument_token' => ..]). Returns the sidecar's normalized quote rows.
     *
     * @param  array<int, array{exchange_segment: string, instrument_token: string}>  $instruments
     * @return array<int, array<string, mixed>>
     */
    public function quotes(array $instruments, ?string $quoteType = null): array
    {
        $data = $this->unwrap(
            $this->http()->post('/quotes', ['instruments' => $instruments, 'quote_type' => $quoteType]),
            'quotes',
        );

        return array_values((array) ($data['quotes'] ?? []));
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

            throw new BrokerFeedException("Kotak sidecar {$operation} failed (HTTP {$response->status()}): {$detail}");
        }

        return (array) $response->json();
    }
}
