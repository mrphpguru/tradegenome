<?php

namespace App\Domain\Validation\DTOs;

/**
 * The trader's pre-registered kill-switches (Strategy Thesis, Step 0.2) — declared before any
 * evidence, so quitting is a checklist, not an emotional 2am decision. Every field is optional
 * (the trader picks which alarms matter). `beatFd` is the opportunity-cost gate: a strategy
 * that can't beat a ~7% risk-free FD isn't worth the risk.
 */
final readonly class FailureCriteria
{
    public function __construct(
        public ?float $maxDrawdownPct = null,
        public ?float $minWinRatePct = null,
        public ?float $minProfitFactor = null,
        public bool $beatFd = false,
        public ?float $maxForwardDeviationPct = null,
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(?array $a): self
    {
        $a ??= [];

        return new self(
            maxDrawdownPct: isset($a['max_drawdown_pct']) ? (float) $a['max_drawdown_pct'] : null,
            minWinRatePct: isset($a['min_win_rate_pct']) ? (float) $a['min_win_rate_pct'] : null,
            minProfitFactor: isset($a['min_profit_factor']) ? (float) $a['min_profit_factor'] : null,
            beatFd: (bool) ($a['beat_fd'] ?? false),
            maxForwardDeviationPct: isset($a['max_forward_deviation_pct']) ? (float) $a['max_forward_deviation_pct'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'max_drawdown_pct' => $this->maxDrawdownPct,
            'min_win_rate_pct' => $this->minWinRatePct,
            'min_profit_factor' => $this->minProfitFactor,
            'beat_fd' => $this->beatFd,
            'max_forward_deviation_pct' => $this->maxForwardDeviationPct,
        ];
    }
}
