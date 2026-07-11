<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Contracts;

use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Model\PassResult;

/**
 * Pass is the contract every compiler transformation implements.
 *
 * Passes are deterministic and isolated: given the same AST and CompilerContext
 * they must produce the same PassResult, and they must hold no state between
 * runs. The PassRunner sorts passes by (phase, priority, name) and executes them
 * sequentially, threading a single AST through the sequence.
 *
 * A pass's identity — name(), phase(), priority() — must be pure and constant.
 */
interface Pass
{
    /**
     * Stable, unique identifier for the pass (used as the ordering tie-breaker
     * and the PassRegistry key). Must be constant for a given pass class.
     */
    public function name(): string;

    /**
     * The coarse pipeline stage this pass belongs to.
     */
    public function phase(): PassPhase;

    /**
     * Ordering weight within a phase, 0–100. Higher runs earlier.
     */
    public function priority(): int;

    /**
     * Execute the pass against the AST.
     *
     * @param  object  $ast  The strategy AST. Typed as object in Sprint 1;
     *                       TODO(SC-ENG-005): narrow to the StrategyAST type.
     * @param  CompilerContext  $context  Read-only provenance/context for the run.
     * @return PassResult The outcome, including this pass's own execution trace.
     */
    public function execute(object $ast, CompilerContext $context): PassResult;
}
