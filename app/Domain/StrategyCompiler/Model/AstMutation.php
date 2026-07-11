<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

/**
 * AstMutation is a record of a single change a pass made to the AST.
 *
 * It is a description of *what changed* for auditability — not an AST node and
 * not the mechanism of change. The real AST + mutation application lands with
 * the AST infrastructure (SC-ENG-005+); Sprint 1 only records mutations so the
 * PassExecutionTrace can report them.
 */
final class AstMutation
{
    /**
     * @param  string  $type  A stable, machine-readable mutation kind (e.g. "annotate", "insert").
     * @param  string  $path  The AST path / node id the mutation targets (opaque string in Sprint 1).
     * @param  string|null  $description  Optional human-readable note for explain traces.
     */
    public function __construct(
        private readonly string $type,
        private readonly string $path,
        private readonly ?string $description = null,
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'path' => $this->path,
            'description' => $this->description,
        ];
    }
}
