<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Exceptions\MarketDataException;
use Illuminate\Support\Facades\Http;

/**
 * Fetches SmartAPI's public scrip master (the full instrument universe — ~160k
 * rows). No API key required, so this is unblocked today. Thin on purpose: the
 * mapping/filtering lives in ScripMasterImporter.
 */
final class SmartApiScripMasterSource
{
    public function __construct(private readonly string $url, private readonly int $timeout = 120) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetch(): array
    {
        $response = Http::timeout($this->timeout)->acceptJson()->get($this->url);

        if ($response->failed()) {
            throw new MarketDataException("Scrip master fetch failed (HTTP {$response->status()}).");
        }

        $rows = $response->json();
        if (! is_array($rows)) {
            throw new MarketDataException('Scrip master returned an unexpected payload.');
        }

        return $rows;
    }
}
