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
        return $this->unwrap($this->http()->get('/session/status'), 'status');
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
