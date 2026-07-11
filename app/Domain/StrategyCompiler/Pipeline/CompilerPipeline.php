<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Pipeline;

use App\Domain\StrategyCompiler\Compiler\PassRunner;
use App\Domain\StrategyCompiler\Contracts\Pass;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Model\PassRunResult;

/**
 * CompilerPipeline is the compiler's execution plan made explicit: a frozen,
 * validated, deterministically-ordered set of passes plus the orchestration to
 * run them.
 *
 * It is immutable after construction (build it via {@see PipelineBuilder}) and
 * owns orchestration — the individual passes remain independent. Ordering and
 * execution are delegated to the {@see PassRunner} (SC-ENG-002), so the pipeline
 * inherits the canonical (phase, priority, name) order and per-run pass
 * isolation without duplicating that logic.
 *
 * Depends only on the public Pass / AST contracts; no Laravel inside.
 */
final class CompilerPipeline
{
    public function __construct(
        private readonly PassRunner $runner,
    ) {}

    /**
     * Run the pipeline against an AST. Ordering + halt behaviour come from the
     * underlying runner; the same passes on the same AST always run identically.
     *
     * @param  object  $ast  The strategy AST. TODO(SC-ENG-005 consumers): narrow to StrategyAst.
     */
    public function run(object $ast, CompilerContext $context): PassRunResult
    {
        return $this->runner->run($ast, $context);
    }

    /**
     * The passes in their canonical execution order.
     *
     * @return array<int, Pass>
     */
    public function passes(): array
    {
        return $this->runner->orderedPasses();
    }

    /**
     * @return array<int, string>
     */
    public function passNames(): array
    {
        return array_map(static fn (Pass $pass): string => $pass->name(), $this->passes());
    }

    /**
     * Distinct phases present, in canonical order.
     *
     * @return array<int, PassPhase>
     */
    public function phases(): array
    {
        $phases = [];

        foreach ($this->passes() as $pass) {
            if (! in_array($pass->phase(), $phases, true)) {
                $phases[] = $pass->phase();
            }
        }

        return $phases;
    }

    /**
     * The passes belonging to a phase, in canonical order.
     *
     * @return array<int, Pass>
     */
    public function passesByPhase(PassPhase $phase): array
    {
        return array_values(array_filter(
            $this->passes(),
            static fn (Pass $pass): bool => $pass->phase() === $phase,
        ));
    }

    public function count(): int
    {
        return count($this->passes());
    }

    public function has(string $passName): bool
    {
        return in_array($passName, $this->passNames(), true);
    }
}
