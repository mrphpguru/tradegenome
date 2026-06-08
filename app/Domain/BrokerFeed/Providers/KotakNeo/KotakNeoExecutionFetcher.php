<?php

namespace App\Domain\BrokerFeed\Providers\KotakNeo;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerImport\Enums\BrokerSource;
use Carbon\CarbonImmutable;

/**
 * Kotak Neo execution fetcher — pulls the day's closed positions from the
 * sidecar and emits IMP-1 NormalizedRows. Single-tenant: the sidecar holds the
 * one account session, so $userId is not used to select an account (the trading
 * date is what keys dedup downstream).
 */
final class KotakNeoExecutionFetcher implements BrokerExecutionFetcher
{
    public function __construct(
        private readonly KotakNeoSidecarClient $client,
        private readonly KotakNeoPositionNormalizer $normalizer,
    ) {}

    /**
     * @return array<int, \App\Domain\BrokerImport\DTOs\NormalizedRow>
     */
    public function fetchClosedPositions(int $userId, CarbonImmutable $referenceDate): array
    {
        return $this->normalizer->normalize($this->client->positions(), $referenceDate);
    }

    public function source(): BrokerSource
    {
        return BrokerSource::KotakNeoPositions;
    }
}
