<?php

namespace App\Domain\Validation\DTOs;

/**
 * Whether a strategy ruleset can be expressed by the current Mode-A engine (Validation
 * context). `ok` = every indicator, operator, and series reference is supported; otherwise
 * `reason` names the first gap (e.g. an opening-range indicator the engine lacks). Drives the
 * Strategy Lab "runnable vs DSL gap" badge — surfaced before a run is attempted, never faked.
 */
final readonly class ExpressibilityResult
{
    public function __construct(
        public bool $ok,
        public ?string $reason = null,
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function gap(string $reason): self
    {
        return new self(false, $reason);
    }
}
