<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Compiler;

use App\Domain\StrategyCompiler\Contracts\Pass;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassResult;
use App\Domain\StrategyCompiler\Model\PassRunResult;
use App\Domain\StrategyCompiler\Registry\PassRegistry;

/**
 * PassRunner executes the registered passes in a deterministic order.
 *
 * Ordering is a total order on (phase, priority, name):
 *   1. phase   — pipeline stage, ascending (input → intent → validation → lowering)
 *   2. priority — descending (higher runs earlier)
 *   3. name    — ascending, alphabetic tie-breaker (names are unique per registry)
 *
 * The same AST object is threaded through every pass in sequence, so each pass
 * sees the state left by the passes before it. When a pass fails and
 * haltOnError is enabled, execution stops and the run is marked halted.
 */
final class PassRunner
{
    public function __construct(
        private readonly PassRegistry $registry,
        private readonly bool $haltOnError = true,
    ) {}

    /**
     * Run every registered pass against the AST in deterministic order.
     *
     * @param  object  $ast  The strategy AST. TODO(SC-ENG-005): narrow to StrategyAST.
     */
    public function run(object $ast, CompilerContext $context): PassRunResult
    {
        $passes = $this->orderedPasses();

        /** @var array<int, PassResult> $results */
        $results = [];
        $halted = false;

        foreach ($passes as $pass) {
            $result = $pass->execute($ast, $context);
            $results[] = $result;

            if ($this->haltOnError && ! $result->success()) {
                $halted = true;
                break;
            }
        }

        return new PassRunResult($results, $halted);
    }

    /**
     * The registered passes sorted into their deterministic execution order.
     *
     * @return array<int, Pass>
     */
    public function orderedPasses(): array
    {
        $passes = $this->registry->instances();

        usort($passes, static function (Pass $a, Pass $b): int {
            return [$a->phase()->order(), -$a->priority(), $a->name()]
                <=> [$b->phase()->order(), -$b->priority(), $b->name()];
        });

        return $passes;
    }
}
