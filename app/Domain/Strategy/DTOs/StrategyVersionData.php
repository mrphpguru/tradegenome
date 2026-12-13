<?php

namespace App\Domain\Strategy\DTOs;

use Carbon\CarbonImmutable;

final class StrategyVersionData
{
    public function __construct(
        public readonly int $strategyId,
        public readonly ?string $entryRules = null,
        public readonly ?string $exitRules = null,
        public readonly ?string $riskRules = null,
        public readonly ?string $timeframe = null,
        public readonly ?array $markets = null,
        public readonly ?string $notes = null,
        public readonly ?CarbonImmutable $effectiveFrom = null,
        public readonly ?array $ir = null,
        public readonly ?string $irHash = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'strategy_id'    => $this->strategyId,
            'entry_rules'    => $this->entryRules,
            'exit_rules'     => $this->exitRules,
            'risk_rules'     => $this->riskRules,
            'timeframe'      => $this->timeframe,
            'markets'        => $this->markets,
            'notes'          => $this->notes,
            'effective_from' => $this->effectiveFrom,
            'ir'             => $this->ir,
            'ir_hash'        => $this->irHash,
        ];
    }
}
