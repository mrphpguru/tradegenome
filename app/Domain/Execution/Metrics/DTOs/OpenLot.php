<?php

namespace App\Domain\Execution\Metrics\DTOs;

final readonly class OpenLot
{
    public function __construct(
        public string $quantity,
        public string $price,
    ) {
    }

    public function withQuantity(string $quantity): self
    {
        return new self($quantity, $this->price);
    }
}
