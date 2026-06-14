<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Regime;

/**
 * Where the trader believes the strategy works — and where it must be avoided (Strategy
 * Thesis, Step 0.7). The pre-registered market-structure read the engine later confronts with
 * PF-by-regime ("your read was right" / "you were wrong"). Reuses the existing Regime enum.
 */
final readonly class RegimeExpectation
{
    /**
     * @param  Regime[]  $works
     * @param  Regime[]  $avoid
     */
    public function __construct(
        public array $works = [],
        public array $avoid = [],
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(?array $a): self
    {
        $a ??= [];

        return new self(
            works: self::regimes($a['works'] ?? []),
            avoid: self::regimes($a['avoid'] ?? []),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'works' => array_map(fn (Regime $r) => $r->value, $this->works),
            'avoid' => array_map(fn (Regime $r) => $r->value, $this->avoid),
        ];
    }

    /** @return Regime[] */
    private static function regimes(array $values): array
    {
        return array_values(array_filter(array_map(fn ($v) => Regime::tryFrom((string) $v), $values)));
    }
}
