<?php

namespace App\Domain\BrokerImport\DTOs;

final readonly class ImportBatchResult
{
    /**
     * @param array<int, int> $executionGroupIds
     * @param array<int, int> $strategyExecutionIds
     */
    public function __construct(
        public string $batchId,
        public array $executionGroupIds,
        public array $strategyExecutionIds,
        public int $tradeLegCount,
    ) {}
}
