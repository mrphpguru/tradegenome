<?php

namespace App\Domain\Validation\DTOs;

/**
 * The trader's pre-registered *performance* expectations (Strategy Fingerprint) — what they
 * expect before any evidence. NOT engine outputs. The verdict later confronts these with the
 * actual backtest/forward numbers (expected vs reality). Every field optional.
 */
final readonly class ThesisExpectations
{
    public function __construct(
        public ?float $winRatePct = null,
        public ?float $profitFactor = null,
        public ?int $monthlyTrades = null,
        public ?float $drawdownPct = null,
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(?array $a): self
    {
        $a ??= [];

        return new self(
            winRatePct: isset($a['win_rate_pct']) ? (float) $a['win_rate_pct'] : null,
            profitFactor: isset($a['profit_factor']) ? (float) $a['profit_factor'] : null,
            monthlyTrades: isset($a['monthly_trades']) ? (int) $a['monthly_trades'] : null,
            drawdownPct: isset($a['drawdown_pct']) ? (float) $a['drawdown_pct'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'win_rate_pct' => $this->winRatePct,
            'profit_factor' => $this->profitFactor,
            'monthly_trades' => $this->monthlyTrades,
            'drawdown_pct' => $this->drawdownPct,
        ];
    }
}
