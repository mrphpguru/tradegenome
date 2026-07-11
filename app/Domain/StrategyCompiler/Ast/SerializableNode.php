<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast;

/**
 * SerializableNode is the AST serialization contract.
 *
 * Every AST participant (nodes, provenance, the AST envelope) produces a
 * deterministic, JSON-serializable associative array. Serialization must be
 * canonical: stable key set, children emitted in their declared order, no
 * wall-clock or environment-dependent content beyond recorded provenance.
 */
interface SerializableNode
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
