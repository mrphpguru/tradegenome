<?php

namespace App\Domain\Validation\Library\DTOs;

/**
 * A CapabilityProvider's answer to "can an engine express/run this strategy?" (a generalization of
 * ExpressibilityResult, scoped to one execution family). Pure — produced without candles or a run.
 */
final readonly class CapabilityVerdict
{
    /**
     * @param  string[]  $requires  named platform capabilities this strategy depends on (diagnostics/roadmap)
     */
    public function __construct(
        public bool $executable,
        public ?string $reason = null,
        public array $requires = [],
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    /** @param string[] $requires */
    public static function no(string $reason, array $requires = []): self
    {
        return new self(false, $reason, $requires);
    }
}
