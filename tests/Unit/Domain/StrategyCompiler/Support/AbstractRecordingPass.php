<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Contracts\Pass;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassExecutionTrace;
use App\Domain\StrategyCompiler\Model\PassResult;
use DateTimeImmutable;

/**
 * Test-only base pass: records its name onto a RecordingAst when it runs and
 * emits a trace. Concrete subclasses fix the identity (name/phase/priority) so
 * the PassRegistry can instantiate them with no constructor arguments.
 */
abstract class AbstractRecordingPass implements Pass
{
    protected function succeeds(): bool
    {
        return true;
    }

    public function execute(object $ast, CompilerContext $context): PassResult
    {
        $startedAt = new DateTimeImmutable;

        if ($ast instanceof RecordingAst) {
            $ast->append($this->name());
        }

        $endedAt = new DateTimeImmutable;
        $ok = $this->succeeds();

        $trace = new PassExecutionTrace(
            $this->name(),
            $this->phase(),
            $this->priority(),
            $startedAt,
            $endedAt,
            mutationCount: 0,
            errorCount: $ok ? 0 : 1,
        );

        return new PassResult(
            success: $ok,
            mutations: [],
            trace: $trace,
            errors: $ok ? [] : ['fail:'.$this->name()],
        );
    }
}
