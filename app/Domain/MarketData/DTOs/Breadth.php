<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Advance/decline breadth for an index basket: how many constituents are up, down,
 * or flat right now. `quoted` is how many constituents actually returned a quote
 * (the bar is drawn over these, so a partial feed still renders honestly).
 */
final readonly class Breadth
{
    public function __construct(
        public int $advances,
        public int $declines,
        public int $unchanged,
        public int $quoted,
        public int $total,
    ) {}

    public static function empty(int $total = 0): self
    {
        return new self(0, 0, 0, 0, $total);
    }

    public function hasData(): bool
    {
        return $this->quoted > 0;
    }

    public function advancePct(): float
    {
        return $this->quoted > 0 ? round($this->advances / $this->quoted * 100, 0) : 0;
    }

    public function declinePct(): float
    {
        return $this->quoted > 0 ? round($this->declines / $this->quoted * 100, 0) : 0;
    }
}
