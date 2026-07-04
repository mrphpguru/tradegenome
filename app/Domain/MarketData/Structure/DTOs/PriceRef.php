<?php

namespace App\Domain\MarketData\Structure\DTOs;

/**
 * The canonical price geometry of a fact (docs/smc-engine-clasic/03 §6): one of three shapes —
 * `level` (a single price), `zone` ({top, bottom}) or `span` ({from_index, to_index} + optional
 * prices). Consumers switch on `shape`, not on fact type, for generic rendering and geometry.
 */
final readonly class PriceRef
{
    /** @param array<string,float|int|null> $values */
    private function __construct(
        public string $shape,
        public array $values,
    ) {}

    public static function level(float $price): self
    {
        return new self('level', ['price' => $price]);
    }

    public static function zone(float $top, float $bottom): self
    {
        return new self('zone', ['top' => $top, 'bottom' => $bottom]);
    }

    public static function span(int $fromIndex, int $toIndex, ?float $fromPrice = null, ?float $toPrice = null): self
    {
        return new self('span', [
            'from_index' => $fromIndex, 'to_index' => $toIndex,
            'from_price' => $fromPrice, 'to_price' => $toPrice,
        ]);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['shape' => $this->shape, 'values' => $this->values];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((string) $a['shape'], (array) ($a['values'] ?? []));
    }
}
