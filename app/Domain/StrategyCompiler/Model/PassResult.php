<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

/**
 * PassResult is the immutable outcome of a single pass execution.
 *
 * A pass reports whether it succeeded, the mutations it recorded against the
 * AST, its own execution trace, and any errors it raised.
 */
final class PassResult
{
    /**
     * @param  bool  $success  Whether the pass completed without a blocking error.
     * @param  array<int, AstMutation>  $mutations  Mutations the pass recorded (empty for no-ops).
     * @param  PassExecutionTrace  $trace  The pass's own audit trace.
     * @param  array<int, string>  $errors  Blocking error messages. TODO(SC-ENG-017):
     *                                      replace string[] with ValidationFinding[].
     */
    public function __construct(
        private readonly bool $success,
        private readonly array $mutations,
        private readonly PassExecutionTrace $trace,
        private readonly array $errors = [],
    ) {}

    public function success(): bool
    {
        return $this->success;
    }

    /**
     * @return array<int, AstMutation>
     */
    public function mutations(): array
    {
        return $this->mutations;
    }

    public function trace(): PassExecutionTrace
    {
        return $this->trace;
    }

    /**
     * @return array<int, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'mutations' => array_map(static fn (AstMutation $m): array => $m->toArray(), $this->mutations),
            'trace' => $this->trace->toArray(),
            'errors' => $this->errors,
        ];
    }
}
