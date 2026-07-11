<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\ContainerTestNode;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\LeafTestNode;

class StrategyNodeTest extends TestCase
{
    private function provenance(): NodeProvenance
    {
        return new NodeProvenance('sc-1.0.0');
    }

    public function test_exposes_identity_category_and_type(): void
    {
        $leaf = new LeafTestNode('leaf_1', $this->provenance(), 'x');

        $this->assertSame('leaf_1', $leaf->nodeId());
        $this->assertSame(NodeCategory::Expression, $leaf->category());
        $this->assertSame('test_leaf', $leaf->nodeType());
        $this->assertSame($this->provenance()->compilerVersion(), $leaf->provenance()->compilerVersion());
    }

    public function test_parent_child_containment_is_ordered(): void
    {
        $a = new LeafTestNode('a', $this->provenance());
        $b = new LeafTestNode('b', $this->provenance());
        $root = new ContainerTestNode('root', $this->provenance(), [$a, $b], 'top');

        $this->assertTrue($root->hasChildren());
        $this->assertCount(2, $root->children());
        // Order is preserved exactly as declared.
        $this->assertSame(['a', 'b'], array_map(static fn (StrategyNode $n) => $n->nodeId(), $root->children()));

        $this->assertFalse($a->hasChildren());
        $this->assertSame([], $a->children());
    }

    public function test_rejects_non_node_children(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be StrategyNode');

        /** @phpstan-ignore-next-line intentionally wrong child type for the test */
        new ContainerTestNode('bad', $this->provenance(), ['not-a-node']);
    }

    public function test_serialization_is_canonical_and_recursive(): void
    {
        $leaf = new LeafTestNode('leaf', $this->provenance(), 'v1');
        $root = new ContainerTestNode('root', $this->provenance(), [$leaf], 'top');

        $arr = $root->toArray();

        $this->assertSame(
            ['node_id', 'category', 'type', 'provenance', 'payload', 'children'],
            array_keys($arr),
        );
        $this->assertSame('root', $arr['node_id']);
        $this->assertSame('structural', $arr['category']);
        $this->assertSame('test_container', $arr['type']);
        $this->assertSame(['label' => 'top'], $arr['payload']);

        // Children serialized recursively, in order.
        $this->assertCount(1, $arr['children']);
        $this->assertSame('leaf', $arr['children'][0]['node_id']);
        $this->assertSame('expression', $arr['children'][0]['category']);
        $this->assertSame(['value' => 'v1'], $arr['children'][0]['payload']);
    }

    public function test_serialization_is_deterministic(): void
    {
        $build = fn (): ContainerTestNode => new ContainerTestNode('root', $this->provenance(), [
            new LeafTestNode('a', $this->provenance(), '1'),
            new LeafTestNode('b', $this->provenance(), '2'),
        ], 'top');

        // Same structure → identical serialization (created_at fixed below).
        $now = new \DateTimeImmutable('2026-07-11T00:00:00+00:00');
        $prov = new NodeProvenance('sc-1.0.0', [], null, $now);
        $one = new ContainerTestNode('r', $prov, [new LeafTestNode('a', $prov)], 't');
        $two = new ContainerTestNode('r', $prov, [new LeafTestNode('a', $prov)], 't');

        $this->assertSame($one->toArray(), $two->toArray());
        $this->assertIsString(json_encode($build()->toArray()));
    }

    public function test_children_accessor_cannot_mutate_the_node(): void
    {
        $leaf = new LeafTestNode('a', $this->provenance());
        $root = new ContainerTestNode('root', $this->provenance(), [$leaf]);

        // PHP arrays are value types: mutating the returned copy must not affect the node.
        $children = $root->children();
        $children[] = new LeafTestNode('sneaky', $this->provenance());

        $this->assertCount(1, $root->children());
    }

    public function test_node_state_is_readonly(): void
    {
        // Immutable construction model: base state is declared readonly.
        $ref = new ReflectionClass(StrategyNode::class);

        foreach (['nodeId', 'provenance', 'children'] as $prop) {
            $this->assertTrue($ref->getProperty($prop)->isReadOnly(), "$prop must be readonly");
        }
    }
}
