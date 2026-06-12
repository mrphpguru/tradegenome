<?php

namespace App\Domain\MarketData\Patterns;

use App\Domain\MarketData\DTOs\OiMigrationView;
use Closure;

/**
 * A rule-defined OI pattern (MD-3 Phase 4C). `direction` is how the move is scored;
 * `conditions` are human-readable for the detail view; `matcher` evaluates a frame's
 * migration view. Storage is designed so discovered (ML) patterns can be added later.
 */
final readonly class PatternDefinition
{
    public function __construct(
        public string $name,
        public string $direction, // bull | bear | neutral
        public string $description,
        public array $conditions,
        public Closure $matcher,
        public string $category = 'flow', // structure | flow | alert (for the research scorecard)
    ) {}

    public function matches(OiMigrationView $view): bool
    {
        return ($this->matcher)($view);
    }
}
