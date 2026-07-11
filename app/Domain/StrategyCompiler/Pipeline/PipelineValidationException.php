<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Pipeline;

use App\Domain\StrategyCompiler\Model\PassPhase;
use RuntimeException;

/**
 * Raised when a pipeline configuration is invalid: a duplicate pass, or a
 * required phase with no pass. Configuration errors are surfaced at build time
 * so a frozen CompilerPipeline is always well-formed.
 */
final class PipelineValidationException extends RuntimeException
{
    public static function duplicatePass(string $passName): self
    {
        return new self(sprintf('Duplicate pass "%s" in the pipeline.', $passName));
    }

    public static function missingRequiredPhase(PassPhase $phase): self
    {
        return new self(sprintf('Pipeline is missing a required phase: %s.', $phase->value));
    }
}
