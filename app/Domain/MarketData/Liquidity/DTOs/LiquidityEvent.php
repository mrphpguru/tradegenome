<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;

/**
 * LE-1 · the "Next Thing To Watch" — a factual statement of price's CURRENT relationship
 * to the nearest/most-relevant liquidity (LE-1 §9). Descriptive only: no predictions, no
 * advice. `label` is system-level factual text the presenter renders; `reference` is the
 * zone it concerns (null for a vacuum).
 */
final readonly class LiquidityEvent
{
    public function __construct(
        public LiquidityEventKind $kind,
        public string $label,
        public ?LiquidityZone $reference,
    ) {}
}
