<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Pipeline;

use App\Domain\StrategyCompiler\Compiler\PassRunner;
use App\Domain\StrategyCompiler\Contracts\Pass;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Registry\PassRegistry;
use InvalidArgumentException;
use RuntimeException;

/**
 * PipelineBuilder assembles and validates a {@see CompilerPipeline}.
 *
 * It collects pass *types* (class-strings, so the pipeline can create isolated
 * instances per run), rejects duplicates, lets the caller declare required
 * phases, and — at build() — validates the configuration and produces an
 * immutable, frozen pipeline. Registration order does not affect the result:
 * the pipeline's order is the canonical (phase, priority, name) sort, so the
 * same set of passes always yields the same pipeline (deterministic).
 *
 * Single-use: once built, the builder cannot be mutated or rebuilt.
 */
final class PipelineBuilder
{
    /** @var array<string, class-string<Pass>> pass name => class */
    private array $passClasses = [];

    /** @var array<string, PassPhase> pass name => phase */
    private array $phaseByName = [];

    /** @var array<int, PassPhase> */
    private array $requiredPhases = [];

    private bool $haltOnError = true;

    private bool $built = false;

    public static function create(): self
    {
        return new self;
    }

    /**
     * Register a pass type.
     *
     * @param  class-string<Pass>  $passClass
     *
     * @throws InvalidArgumentException When the class is not a Pass.
     * @throws PipelineValidationException When a pass with the same name is already added.
     * @throws RuntimeException When the builder has already been built.
     */
    public function add(string $passClass): self
    {
        $this->guardNotBuilt();

        if (! is_a($passClass, Pass::class, true)) {
            throw new InvalidArgumentException(
                sprintf('Class "%s" does not implement %s.', $passClass, Pass::class)
            );
        }

        $pass = new $passClass;
        $name = $pass->name();

        if (isset($this->passClasses[$name])) {
            throw PipelineValidationException::duplicatePass($name);
        }

        $this->passClasses[$name] = $passClass;
        $this->phaseByName[$name] = $pass->phase();

        return $this;
    }

    /**
     * Declare one or more phases that the built pipeline must contain.
     */
    public function requirePhase(PassPhase ...$phases): self
    {
        $this->guardNotBuilt();

        foreach ($phases as $phase) {
            $this->requiredPhases[] = $phase;
        }

        return $this;
    }

    /**
     * Whether the pipeline halts on the first failing pass (default true).
     */
    public function haltOnError(bool $halt): self
    {
        $this->guardNotBuilt();
        $this->haltOnError = $halt;

        return $this;
    }

    /**
     * Validate the configuration and produce an immutable, frozen pipeline.
     *
     * @throws PipelineValidationException When a required phase has no pass.
     * @throws RuntimeException When the builder has already been built.
     */
    public function build(): CompilerPipeline
    {
        $this->guardNotBuilt();

        $presentPhases = array_values($this->phaseByName);
        foreach ($this->requiredPhases as $required) {
            if (! in_array($required, $presentPhases, true)) {
                throw PipelineValidationException::missingRequiredPhase($required);
            }
        }

        $registry = new PassRegistry;
        foreach ($this->passClasses as $passClass) {
            $registry->register($passClass);
        }
        $registry->freeze();

        $this->built = true;

        return new CompilerPipeline(new PassRunner($registry, $this->haltOnError));
    }

    private function guardNotBuilt(): void
    {
        if ($this->built) {
            throw new RuntimeException('PipelineBuilder cannot be reused after build().');
        }
    }
}
