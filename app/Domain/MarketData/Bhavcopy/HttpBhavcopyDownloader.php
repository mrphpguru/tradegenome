<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Downloads bhavcopy files over HTTP with a browser-like UA (the exchange archives
 * reject default agents), unzipping the CSV when the source is zipped. Returns null
 * on any failure (missing file = holiday/non-trading day) so the backfill keeps going.
 */
final class HttpBhavcopyDownloader implements BhavcopyDownloader
{
    public function csv(BhavcopySource $source, CarbonImmutable $date): ?string
    {
        $url = $source->url($date);
        if ($url === '') {
            return null;
        }

        // Some archives (BSE) gate on a same-origin Referer; derive it from the host.
        $referer = preg_replace('#^(https?://[^/]+)/.*$#', '$1/', $url);

        // A connection failure (DNS or network blip) is retried; if it persists it is thrown, so the caller can tell
        // it from a missing file (= holiday / non-trading day, null) — 2 Dec 2026: one DNS timeout stopped a backfill.
        $response = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Accept' => 'text/csv,application/octet-stream,application/zip,*/*',
            'Referer' => $referer,
        ])->timeout(60)->retry(3, fn (int $attempt) => $attempt * 5000,
            fn (\Throwable $e) => $e instanceof ConnectionException, throw: false)->get($url);

        if ($response->failed()) {
            return null;
        }

        return $source->isZipped() ? $this->unzip($response->body()) : $response->body();
    }

    /** Extract the first .csv entry from a zip blob (ZipArchive if present, else pure-PHP). */
    private function unzip(string $blob): ?string
    {
        if (class_exists(\ZipArchive::class)) {
            return $this->unzipWithExtension($blob);
        }

        return $this->inflateFirstCsv($blob);
    }

    private function unzipWithExtension(string $blob): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bhav');
        if ($tmp === false) {
            return null;
        }

        try {
            file_put_contents($tmp, $blob);
            $zip = new \ZipArchive;
            if ($zip->open($tmp) !== true) {
                return null;
            }

            $csv = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.csv')) {
                    $csv = $zip->getFromIndex($i) ?: null;
                    break;
                }
            }
            $zip->close();

            return $csv;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Pure-PHP fallback (no ext-zip): walk the central directory, find the .csv entry,
     * read its local data and inflate (deflate) or take it raw (stored). Relies only
     * on zlib's gzinflate. Sufficient for single-CSV bhavcopy zips.
     */
    private function inflateFirstCsv(string $blob): ?string
    {
        $eocd = strrpos($blob, "PK\x05\x06");
        if ($eocd === false) {
            return null;
        }

        $count = unpack('v', substr($blob, $eocd + 10, 2))[1];
        $p = unpack('V', substr($blob, $eocd + 16, 4))[1]; // central directory offset

        for ($i = 0; $i < $count; $i++) {
            if (substr($blob, $p, 4) !== "PK\x01\x02") {
                break;
            }
            $method = unpack('v', substr($blob, $p + 10, 2))[1];
            $compSize = unpack('V', substr($blob, $p + 20, 4))[1];
            $nameLen = unpack('v', substr($blob, $p + 28, 2))[1];
            $extraLen = unpack('v', substr($blob, $p + 30, 2))[1];
            $commentLen = unpack('v', substr($blob, $p + 32, 2))[1];
            $localOffset = unpack('V', substr($blob, $p + 42, 4))[1];
            $name = substr($blob, $p + 46, $nameLen);
            $p += 46 + $nameLen + $extraLen + $commentLen;

            if (! str_ends_with(strtolower($name), '.csv') || substr($blob, $localOffset, 4) !== "PK\x03\x04") {
                continue;
            }

            $lNameLen = unpack('v', substr($blob, $localOffset + 26, 2))[1];
            $lExtraLen = unpack('v', substr($blob, $localOffset + 28, 2))[1];
            $data = substr($blob, $localOffset + 30 + $lNameLen + $lExtraLen, $compSize);

            return $method === 0 ? $data : (gzinflate($data) ?: null);
        }

        return null;
    }
}
