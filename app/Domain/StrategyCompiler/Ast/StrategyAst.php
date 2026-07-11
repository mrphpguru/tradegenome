<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast;

/**
 * StrategyAst is the root envelope of a strategy's Abstract Syntax Tree.
 *
 * It anchors the tree: a single root {@see StrategyNode} plus AST-level
 * metadata (its id and the compiler version that produced it). The AST is the
 * primary, authoritative internal representation of a strategy (SC-1_03); this
 * envelope is what compiler passes receive and thread through the pipeline.
 *
 * Immutable: the root is fixed at construction.
 *
 * TODO(SC-ENG-006): the deterministic `astId` (a hash of the canonical tree)
 * is assigned by the NodeFactory / construction pass. It is accepted here so
 * the envelope is complete and serializable in the meantime.
 */
final class StrategyAst implements SerializableNode
{
    public function __construct(
        private readonly string $astId,
        private readonly string $compilerVersion,
        private readonly StrategyNode $root,
    ) {}

    public function astId(): string
    {
        return $this->astId;
    }

    public function compilerVersion(): string
    {
        return $this->compilerVersion;
    }

    public function root(): StrategyNode
    {
        return $this->root;
    }

    /**
     * Canonical serialization of the whole tree, root-first.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ast_id' => $this->astId,
            'compiler_version' => $this->compilerVersion,
            'root' => $this->root->toArray(),
        ];
    }
}
