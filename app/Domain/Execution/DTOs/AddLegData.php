<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use Carbon\CarbonImmutable;

/**
 * For mid-execution legs: scale-ins and partial exits.
 * Caller specifies kind + side explicitly to avoid action-side guessing.
 */
final class AddLegData
{
    public function __construct(
        public readonly LegKind $kind,
        public readonly LegSide $side,
        public readonly string $quantity,
        public readonly string $price,
        public readonly CarbonImmutable $executedAt,
        public readonly ?string $fees = null,
        public readonly ?string $brokerOrderId = null,
        public readonly ?string $notes = null,
    ) {
    }
}
