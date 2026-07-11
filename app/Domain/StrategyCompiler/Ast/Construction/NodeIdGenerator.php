<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Construction;

use App\Domain\StrategyCompiler\Ast\StrategyNode;
use InvalidArgumentException;

/**
 * NodeIdGenerator produces deterministic, content-addressed AST identities.
 *
 * A node's id is a hash of its *structural content* — its type, its canonical
 * payload, and the ids of its children — and nothing else. This is the identity
 * guarantee the compiler relies on (SC-ENG-005 left node ids as a TODO for this
 * story): the same structure always yields the same id, structurally-identical
 * subtrees share an id (content addressing / dedup), and identity is
 * independent of provenance, wall-clock, or object identity (Doctrine 6).
 *
 * Canonical construction rule: payload maps are key-sorted recursively before
 * hashing, so key ordering never affects identity; child order IS significant
 * and is preserved (children are ordered).
 *
 * Business node types are out of scope — this infrastructure is what their
 * constructors will call to derive their own ids in later stories.
 */
final class NodeIdGenerator
{
    private const NODE_PREFIX = 'node_';

    private const AST_PREFIX = 'ast_';

    /**
     * Content-addressed id for a node from its raw structural content.
     *
     * @param  string  $nodeType  The node's stable type tag.
     * @param  array<string, mixed>  $payload  The node's own fields (excludes provenance).
     * @param  array<int, string>  $childIds  Ordered ids of the node's children.
     */
    public function forContent(string $nodeType, array $payload, array $childIds): string
    {
        return self::NODE_PREFIX.$this->hash([
            'type' => $nodeType,
            'payload' => $this->canonicalize($payload),
            'children' => array_values($childIds),
        ]);
    }

    /**
     * Convenience: content-addressed id for a node whose children are already
     * constructed StrategyNodes (their ids are read in order).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, StrategyNode>  $children
     *
     * @throws InvalidArgumentException When a child is not a StrategyNode.
     */
    public function forNode(string $nodeType, array $payload, array $children): string
    {
        $childIds = [];

        foreach ($children as $child) {
            if (! $child instanceof StrategyNode) {
                throw new InvalidArgumentException('forNode expects StrategyNode children.');
            }

            $childIds[] = $child->nodeId();
        }

        return $this->forContent($nodeType, $payload, $childIds);
    }

    /**
     * Deterministic id for a whole AST, from its root id and the compiler version.
     */
    public function forAst(string $compilerVersion, string $rootId): string
    {
        return self::AST_PREFIX.$this->hash([
            'compiler_version' => $compilerVersion,
            'root' => $rootId,
        ]);
    }

    /**
     * Hash a canonical structure to a stable hex digest.
     *
     * @param  array<string, mixed>  $data
     */
    private function hash(array $data): string
    {
        return hash('sha256', (string) json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * Recursively key-sort associative arrays so payload key ordering does not
     * affect identity. Lists (and scalars) keep their order.
     */
    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);

        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[$key] = $this->canonicalize($item);
        }

        if (! $isList) {
            ksort($canonical);
        }

        return $canonical;
    }
}
