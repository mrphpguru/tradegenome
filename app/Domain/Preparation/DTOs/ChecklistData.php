<?php

namespace App\Domain\Preparation\DTOs;

final readonly class ChecklistData
{
    public function __construct(
        public int $userId,
        public int $strategyExecutionId,
        public bool $biasConfirmed = false,
        public bool $trendConfirmed = false,
        public bool $liquidityIdentified = false,
        public bool $riskCalculated = false,
        public bool $positionSizeValid = false,
        public ?string $notes = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'user_id'              => $this->userId,
            'strategy_execution_id' => $this->strategyExecutionId,
            'bias_confirmed'       => $this->biasConfirmed,
            'trend_confirmed'      => $this->trendConfirmed,
            'liquidity_identified' => $this->liquidityIdentified,
            'risk_calculated'      => $this->riskCalculated,
            'position_size_valid'  => $this->positionSizeValid,
            'notes'                => $this->notes,
        ];
    }
}
