<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast;

use App\Domain\StrategyCompiler\Enum\NodeCategory;
use InvalidArgumentException;

/**
 * StrategyNode is the immutable base of every node in the Strategy AST.
 *
 * It provides the four things every node shares:
 *   - identity     — a stable {@see nodeId()} (deterministic hashing is SC-ENG-006);
 *   - provenance    — {@see NodeProvenance}, present on every node (SC-1_07 §6);
 *   - structure     — an ordered list of child nodes ({@see children()}), which
 *                     expresses parent→child containment top-down. Nodes do NOT
 *                     hold upward parent pointers (see ADR: immutable value
 *                     semantics forbid the resulting cycles/shared mutation);
 *   - serialization — a canonical {@see toArray()} envelope (template method).
 *
 * Construction is immutable: a node is built complete with its children and its
 * readonly state never changes afterwards. Editing (AST patches) produces new
 * nodes in later stories.
 *
 * Visitor extension point: {@see children()} is the traversal seam that the
 * NodeVisitor pattern (SC-ENG-003) builds on; no `accept()` is defined here on
 * purpose — the visitor contract is a separate story.
 *
 * Concrete node types (Entry, Exit, Condition, expression primitives, …) are
 * out of scope for this foundation and arrive in later stories; each declares
 * its {@see category()} and a stable {@see nodeType()} tag, and contributes its
 * own fields via {@see payload()}.
 */
abstract class StrategyNode implements SerializableNode
{
    /**
     * @param  string  $nodeId  Stable node identity. TODO(SC-ENG-006): assigned by the
     *                          NodeFactory as a deterministic structural hash.
     * @param  NodeProvenance  $provenance  Authoritative trace for this node.
     * @param  array<int, StrategyNode>  $children  Ordered direct children (top-down containment).
     *
     * @throws InvalidArgumentException When any child is not a StrategyNode.
     */
    public function __construct(
        private readonly string $nodeId,
        private readonly NodeProvenance $provenance,
        private readonly array $children = [],
    ) {
        foreach ($children as $child) {
            if (! $child instanceof StrategyNode) {
                throw new InvalidArgumentException(
                    'All children of a StrategyNode must be StrategyNode instances.'
                );
            }
        }
    }

    /**
     * The foundational category this node belongs to.
     */
    abstract public function category(): NodeCategory;

    /**
     * Stable, machine-readable type tag (e.g. "entry", "comparison").
     *
     * Kept as a string — not a closed enum — so concrete node types can be added
     * in later stories without amending a central taxonomy.
     */
    abstract public function nodeType(): string;

    /**
     * Subclass-specific fields for serialization. The base owns the common
     * envelope (id, category, type, provenance, children); subclasses return
     * only their own payload here.
     *
     * @return array<string, mixed>
     */
    abstract protected function payload(): array;

    public function nodeId(): string
    {
        return $this->nodeId;
    }

    public function provenance(): NodeProvenance
    {
        return $this->provenance;
    }

    /**
     * Ordered direct children. This is the traversal/visitor extension point.
     *
     * @return array<int, StrategyNode>
     */
    public function children(): array
    {
        return $this->children;
    }

    public function hasChildren(): bool
    {
        return $this->children !== [];
    }

    /**
     * Canonical, deterministic serialization of this node and its subtree.
     *
     * Key set is fixed and children are emitted in declared order, so the same
     * tree always serializes to the same array (SC-ENG-005 acceptance).
     *
     * @return array<string, mixed>
     */
    final public function toArray(): array
    {
        return [
            'node_id' => $this->nodeId,
            'category' => $this->category()->value,
            'type' => $this->nodeType(),
            'provenance' => $this->provenance->toArray(),
            'payload' => $this->payload(),
            'children' => array_map(
                static fn (StrategyNode $child): array => $child->toArray(),
                $this->children,
            ),
        ];
    }
}
