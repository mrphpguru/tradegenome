<?php

namespace App\Domain\Execution\DTOs;

use Carbon\CarbonImmutable;

final class ExecutionGroupData
{
    public function __construct(
        public readonly int $userId,
        public readonly int $strategyVersionId,
        public readonly CarbonImmutable $decidedAt,
        public readonly ?string $label = null,
        public readonly ?string $notes = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'user_id'             => $this->userId,
            'strategy_version_id' => $this->strategyVersionId,
            'label'               => $this->label,
            'notes'               => $this->notes,
            'decided_at'          => $this->decidedAt,
        ];
    }
}
