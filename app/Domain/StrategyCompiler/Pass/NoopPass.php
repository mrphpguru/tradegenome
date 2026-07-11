<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Pass;

use App\Domain\StrategyCompiler\Contracts\Pass;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassExecutionTrace;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Model\PassResult;
use DateTimeImmutable;

/**
 * NoopPass is the reference pass: it does nothing and mutates nothing.
 *
 * It exists to exercise the PassRunner / PassRegistry framework in tests and to
 * serve as the minimal template for real passes (SC-ENG-013+).
 */
final class NoopPass implements Pass
{
    public function name(): string
    {
        return 'noop';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Input;
    }

    public function priority(): int
    {
        return 0;
    }

    public function execute(object $ast, CompilerContext $context): PassResult
    {
        $startedAt = new DateTimeImmutable;
        // No-op: the AST is left exactly as received.
        $endedAt = new DateTimeImmutable;

        $trace = new PassExecutionTrace(
            $this->name(),
            $this->phase(),
            $this->priority(),
            $startedAt,
            $endedAt,
            mutationCount: 0,
            errorCount: 0,
        );

        return new PassResult(success: true, mutations: [], trace: $trace, errors: []);
    }
}
