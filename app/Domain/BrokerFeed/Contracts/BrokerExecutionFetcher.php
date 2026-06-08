<?php

namespace App\Domain\BrokerFeed\Contracts;

use App\Domain\BrokerImport\Enums\BrokerSource;
use Carbon\CarbonImmutable;

/**
 * Pulls completed round-trips from the broker as IMP-1 NormalizedRows, so
 * feed data joins the existing composition + materialization path. The
 * provider's day position book is current-day only; historical days still
 * use the IMP-1 CSV / contract-note import.
 */
interface BrokerExecutionFetcher
{
    /**
     * @return array<int, \App\Domain\BrokerImport\DTOs\NormalizedRow>
     */
    public function fetchClosedPositions(int $userId, CarbonImmutable $referenceDate): array;

    /**
     * Import provenance for rows this fetcher produces — the authority on what
     * `imported_from` (and the dedup namespace) should be. The fetcher knows its
     * own source; callers must not hardcode it.
     */
    public function source(): BrokerSource;
}
