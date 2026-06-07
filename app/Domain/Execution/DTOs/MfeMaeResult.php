<?php

namespace App\Domain\Execution\DTOs;

/**
 * Max favorable / adverse excursion for one closed execution leg, derived from
 * candle high/low over the trade window. Decimal-as-string (bcmath). Points and
 * percent are favorable-positive / adverse-negative; R reuses the execution's own
 * planned-risk basis (PnlCalculator) so it's comparable to realized_r, and is null
 * when planned values are missing.
 */
final readonly class MfeMaeResult
{
    public function __construct(
        public string $mfePoints,
        public string $maePoints,
        public ?string $mfePercent,
        public ?string $maePercent,
        public ?string $mfeR,
        public ?string $maeR,
    ) {}
}
