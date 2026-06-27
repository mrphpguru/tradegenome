<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\DeployVerdict;

/**
 * The Thesis-vs-Reality review (Phase 3A §1): a locked Strategy Thesis graded line by line against
 * the backtest evidence. Read-only and derive-on-read — every row traces to an engine output.
 * `confidenceAfter` is the §3 reality figure on the same 1–10 scale as the declared confidence;
 * the gap between them is the trader's calibration. Sample-size gated: below the trade floor the
 * overall verdict is Inconclusive, never a fabricated go-ahead.
 */
final readonly class ThesisVsRealityReport
{
    /** @param VerdictRow[] $rows */
    public function __construct(
        public string $strategy,
        public bool $hasThesis,
        public bool $hasEvidence,
        public int $tradeCount,
        public array $rows,
        public ?int $confidenceBefore,
        public ?int $confidenceAfter,
        public DeployVerdict $overall,
        public string $overallNote,
    ) {}

    /** The declared-vs-reality confidence gap (positive = overconfident), null until graded. */
    public function confidenceGap(): ?int
    {
        if ($this->confidenceBefore === null || $this->confidenceAfter === null) {
            return null;
        }

        return $this->confidenceBefore - $this->confidenceAfter;
    }
}
