<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\VerdictOutcome;

/**
 * One graded line of the Thesis-vs-Reality review (Phase 3A): what the trader signed, what the
 * evidence showed, and the verdict it drives. `declared`/`actual` are display strings already
 * formatted for the column; `note` carries the signed delta or the descriptive drift tell. Every
 * actual traces to an existing engine output (BacktestSummary / regime breakdown / forward).
 */
final readonly class VerdictRow
{
    public function __construct(
        public string $category,     // e.g. "Win rate", "Drawdown", "Regime read", "Kill: Max drawdown"
        public ?string $declared,    // "What I signed" — null when nothing was pre-registered
        public ?string $actual,      // "What happened" — null when no evidence for this line
        public VerdictOutcome $outcome,
        public ?string $note = null, // signed delta / descriptive tell
    ) {}
}
