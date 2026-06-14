<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\CapitalPlanMode;

/**
 * The trader's intended allocation if the strategy passes (Strategy Thesis, Step 0.3). For a
 * fixed rung `amount` is the rupee figure; for a portfolio rung `portfolioPct` is the share.
 * Observe/paper rungs carry neither.
 */
final readonly class CapitalPlan
{
    public function __construct(
        public CapitalPlanMode $mode,
        public ?float $amount = null,
        public ?float $portfolioPct = null,
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(?array $a): self
    {
        $a ??= [];

        return new self(
            mode: CapitalPlanMode::tryFrom((string) ($a['mode'] ?? '')) ?? CapitalPlanMode::ObserveOnly,
            amount: isset($a['amount']) ? (float) $a['amount'] : null,
            portfolioPct: isset($a['portfolio_pct']) ? (float) $a['portfolio_pct'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'amount' => $this->amount,
            'portfolio_pct' => $this->portfolioPct,
        ];
    }
}
