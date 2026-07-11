<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast;

use App\Domain\StrategyCompiler\Model\SourceRef;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * NodeProvenance is the authoritative trace attached to every AST node.
 *
 * It records where a node came from (source references), which compiler
 * produced it, who authored it, when, and which prior nodes/inputs it was
 * derived from. Per the taxonomy (SC-1_07 §6), provenance is present on every
 * node and becomes immutable once a Version is created; here it is modelled as
 * an immutable value object.
 *
 * TODO(SC-ENG-006): the NodeFactory will populate provenance (and the
 * deterministic node id) as it constructs nodes.
 */
final class NodeProvenance implements SerializableNode
{
    /**
     * @param  string  $compilerVersion  Compiler that produced the node (e.g. "sc-1.0.0").
     * @param  array<int, SourceRef>  $sourceRefs  Origin references (file/line/column snippets).
     * @param  string|null  $author  User id/email that authored or last edited the node.
     * @param  DateTimeImmutable  $createdAt  When the node was created.
     * @param  array<int, string>  $derivedFrom  Node ids / input ids this node was derived from.
     */
    public function __construct(
        private readonly string $compilerVersion,
        private readonly array $sourceRefs = [],
        private readonly ?string $author = null,
        private readonly DateTimeImmutable $createdAt = new DateTimeImmutable,
        private readonly array $derivedFrom = [],
    ) {}

    public function compilerVersion(): string
    {
        return $this->compilerVersion;
    }

    /**
     * @return array<int, SourceRef>
     */
    public function sourceRefs(): array
    {
        return $this->sourceRefs;
    }

    public function author(): ?string
    {
        return $this->author;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return array<int, string>
     */
    public function derivedFrom(): array
    {
        return $this->derivedFrom;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'compiler_version' => $this->compilerVersion,
            'source_refs' => array_map(static fn (SourceRef $ref): array => $ref->toArray(), $this->sourceRefs),
            'author' => $this->author,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
            'derived_from' => $this->derivedFrom,
        ];
    }
}
