<?php

namespace App\Domain\BrokerImport\DTOs;

final readonly class ImportTradeDraft
{
    /**
     * @param array<int, ImportLegDraft> $legs
     */
    public function __construct(
        public string $name,
        public array $legs,
        public int $strategyVersionId,
    ) {}

    public function legCount(): int
    {
        return count($this->legs);
    }

    public function netPnl(): string
    {
        $total = '0';
        foreach ($this->legs as $leg) {
            $total = bcadd($total, $leg->row->realizedPnl, 8);
        }
        return $total;
    }
}
