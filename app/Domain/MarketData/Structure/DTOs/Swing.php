<?php

namespace App\Domain\MarketData\Structure\DTOs;

use App\Domain\MarketData\Structure\Enums\SwingKind;
use App\Domain\MarketData\Structure\Enums\SwingScope;

/**
 * One detected swing pivot — a first-class, immutable Layer-1 structure fact
 * (docs/smc-engine-clasic/00_ARCHITECTURE.md §5). Carries where it formed (`barIndex`) and where it
 * became knowable (`confirmedAtIndex = barIndex + strength`), so a backtest as-of bar T can honour
 * the no-look-ahead rule by ignoring pivots with `confirmedAtIndex > T`.
 */
final readonly class Swing
{
    public function __construct(
        public int $barIndex,
        public ?string $ts,
        public float $price,
        public SwingKind $kind,
        public SwingScope $scope,
        public int $strength,
        public int $confirmedAtIndex,
    ) {}

    public function isHigh(): bool
    {
        return $this->kind === SwingKind::High;
    }

    public function isExternal(): bool
    {
        return $this->scope === SwingScope::External;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'bar_index' => $this->barIndex,
            'ts' => $this->ts,
            'price' => $this->price,
            'kind' => $this->kind->value,
            'scope' => $this->scope->value,
            'strength' => $this->strength,
            'confirmed_at_index' => $this->confirmedAtIndex,
        ];
    }
}
