<?php

namespace App\Domain\MarketData\Services;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Exceptions\MarketDataException;
use Illuminate\Support\Facades\Http;

/**
 * Source for Kotak's instrument universe. The sidecar (holding the Kotak session)
 * returns the per-segment scrip-master CSV URLs; the CSVs themselves are public, so
 * we download + parse them here. Kotak tokens differ from other brokers', hence a
 * separate source feeding instrument_master rows with source='kotak'.
 */
final class KotakScripMasterSource
{
    public function __construct(
        private readonly KotakNeoSidecarClient $sidecar,
        private readonly int $timeout = 120,
    ) {}

    /**
     * CSV URLs for the requested segments (matched against the file name).
     *
     * @param  array<int, string>  $segments  e.g. ['nse_cm','nse_fo','mcx_fo']
     * @return array<string, string>  segment => url
     */
    public function urlsForSegments(array $segments): array
    {
        $paths = $this->sidecar->scripMasterPaths();
        $matched = [];

        foreach ($segments as $segment) {
            foreach ($paths as $url) {
                $file = basename((string) parse_url($url, PHP_URL_PATH));
                // nse_cm → "nse_cm-v1.csv"; nse_fo → "nse_fo.csv". Anchor to avoid nse_cm⊂nse_com.
                if (preg_match('/^'.preg_quote($segment, '/').'(-v\d+)?\.csv$/i', $file)) {
                    $matched[$segment] = $url;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * Download one segment CSV and yield each data row as an assoc array keyed by
     * normalized header (trimmed, trailing ';' stripped).
     *
     * @return iterable<int, array<string, string>>
     */
    public function rows(string $url): iterable
    {
        $response = Http::timeout($this->timeout)->get($url);

        if ($response->failed()) {
            throw new MarketDataException("Kotak scrip CSV fetch failed (HTTP {$response->status()}): {$url}");
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($response->body()));
        if ($lines === false || $lines === []) {
            return;
        }

        $headers = array_map(fn ($h) => rtrim(trim($h), ';'), str_getcsv(array_shift($lines)));

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $cells = str_getcsv($line);
            if (count($cells) < count($headers)) {
                $cells = array_pad($cells, count($headers), null);
            }
            yield array_combine($headers, array_slice($cells, 0, count($headers)));
        }
    }
}
