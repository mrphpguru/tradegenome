<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;

/**
 * Fetches a bhavcopy file's CSV text for a date (handling the zip wrapper). Behind an
 * interface so the backfill service is testable without real network/zip handling.
 */
interface BhavcopyDownloader
{
    public function csv(BhavcopySource $source, CarbonImmutable $date): ?string;
}
