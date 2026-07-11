<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

/**
 * PassRunResult is the immutable envelope for a full PassRunner run.
 *
 * It holds the per-pass results in the exact order they executed and whether
 * the run halted early on a critical error. It is the single JSON-serializable
 * artifact that "shows order" for a run (see SC-ENG-002 acceptance criteria).
 *
 * See ADR-SC-ENG-002-01 for why this envelope exists beyond the per-pass
 * PassResult.
 */
final class PassRunResult
{
    /**
     * @param  array<int, PassResult>  $results  Per-pass results in execution order.
     * @param  bool  $halted  True if execution stopped before running every pass.
     */
    public function __construct(
        private readonly array $results,
        private readonly bool $halted = false,
    ) {}

    /**
     * @return array<int, PassResult>
     */
    public function results(): array
    {
        return $this->results;
    }

    /**
     * The execution traces, in order — the run's "order" artifact.
     *
     * @return array<int, PassExecutionTrace>
     */
    public function traces(): array
    {
        return array_map(static fn (PassResult $r): PassExecutionTrace => $r->trace(), $this->results);
    }

    /**
     * Pass names in execution order.
     *
     * @return array<int, string>
     */
    public function orderedPassNames(): array
    {
        return array_map(static fn (PassResult $r): string => $r->trace()->passName(), $this->results);
    }

    public function halted(): bool
    {
        return $this->halted;
    }

    public function success(): bool
    {
        if ($this->halted) {
            return false;
        }

        foreach ($this->results as $result) {
            if (! $result->success()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'halted' => $this->halted,
            'success' => $this->success(),
            'ordered_pass_names' => $this->orderedPassNames(),
            'results' => array_map(static fn (PassResult $r): array => $r->toArray(), $this->results),
        ];
    }
}
