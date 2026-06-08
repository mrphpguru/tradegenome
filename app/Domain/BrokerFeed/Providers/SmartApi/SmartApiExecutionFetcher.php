<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerImport\Enums\BrokerSource;
use Carbon\CarbonImmutable;

final class SmartApiExecutionFetcher implements BrokerExecutionFetcher
{
    public function __construct(
        private readonly BrokerSessionProvider $sessions,
        private readonly SmartApiClient $client,
        private readonly SmartApiPositionNormalizer $normalizer,
    ) {}

    /**
     * @return array<int, \App\Domain\BrokerImport\DTOs\NormalizedRow>
     */
    public function fetchClosedPositions(int $userId, CarbonImmutable $referenceDate): array
    {
        $session = $this->sessions->ensureFresh($userId);
        $positions = $this->client->getPositionBook($session->jwtToken);

        return $this->normalizer->normalize($positions, $referenceDate);
    }

    public function source(): BrokerSource
    {
        return BrokerSource::SmartApiPositions;
    }
}
