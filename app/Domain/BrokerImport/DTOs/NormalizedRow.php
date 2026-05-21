<?php

namespace App\Domain\BrokerImport\DTOs;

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
