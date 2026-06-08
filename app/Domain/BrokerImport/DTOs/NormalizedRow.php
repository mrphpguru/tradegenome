<?php

namespace App\Domain\BrokerImport\DTOs;

use App\Domain\Execution\Enums\Direction;
use Carbon\CarbonImmutable;

final readonly class NormalizedRow
{
    public function __construct(
        public string $symbolRaw,
        public ?string $underlying,
        public ?int $strike,
        public ?string $optType,
        public ?CarbonImmutable $expiry,
        public ?string $exchange,
        public string $product,
        public int $buyQty,
        public string $buyAvgPrice,
        public int $sellQty,
        public string $sellAvgPrice,
        public string $realizedPnl,
        public string $status,
        public bool $unparseable,
        public ?string $unparseableReason = null,
        // IMP-2 contract-note path (data-aware). Null on the IMP-1 CSV path,
        // where the importer falls back to NSE session open/close times and
        // the trader sets direction during composition.
        public ?CarbonImmutable $openedAt = null,
        public ?CarbonImmutable $closedAt = null,
        public ?Direction $direction = null,
    ) {}

    public function isParseable(): bool
    {
        return ! $this->unparseable;
    }

    public function clusterKey(): ?string
    {
        if (! $this->isParseable()) {
            return null;
        }
        return $this->underlying.'|'.$this->expiry?->format('Y-m-d');
    }
}
