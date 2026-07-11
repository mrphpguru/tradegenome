<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Construction;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Construction\ConstructedNode;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\LeafTestNode;

class NodeIdGeneratorTest extends TestCase
{
    private NodeIdGenerator $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new NodeIdGenerator;
    }

    public function test_id_is_deterministic_across_many_runs(): void
    {
        $first = $this->ids->forContent('leaf', ['value' => 'x'], []);

        for ($i = 0; $i < 200; $i++) {
            $this->assertSame($first, $this->ids->forContent('leaf', ['value' => 'x'], []), "run #$i diverged");
        }

        $this->assertStringStartsWith('node_', $first);
    }

    public function test_different_content_yields_different_ids(): void
    {
        $a = $this->ids->forContent('leaf', ['value' => 'x'], []);
        $b = $this->ids->forContent('leaf', ['value' => 'y'], []);
        $c = $this->ids->forContent('other', ['value' => 'x'], []); // different type
        $d = $this->ids->forContent('leaf', ['value' => 'x'], ['node_child']); // different children

        $this->assertNotSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertNotSame($a, $d);
    }

    public function test_payload_key_order_does_not_affect_id(): void
    {
        $a = $this->ids->forContent('cmp', ['left' => 1, 'right' => 2], []);
        $b = $this->ids->forContent('cmp', ['right' => 2, 'left' => 1], []);

        $this->assertSame($a, $b);
    }

    public function test_nested_payload_key_order_does_not_affect_id(): void
    {
        $a = $this->ids->forContent('n', ['p' => ['b' => 1, 'a' => 2]], []);
        $b = $this->ids->forContent('n', ['p' => ['a' => 2, 'b' => 1]], []);

        $this->assertSame($a, $b);
    }

    public function test_child_order_is_significant(): void
    {
        $a = $this->ids->forContent('seq', [], ['node_a', 'node_b']);
        $b = $this->ids->forContent('seq', [], ['node_b', 'node_a']);

        $this->assertNotSame($a, $b);
    }

    public function test_for_node_reads_child_ids_in_order(): void
    {
        $prov = new NodeProvenance('sc-1.0.0');
        $childA = new LeafTestNode('node_a', $prov);
        $childB = new LeafTestNode('node_b', $prov);

        $viaNodes = $this->ids->forNode('seq', ['op' => 'AND'], [$childA, $childB]);
        $viaContent = $this->ids->forContent('seq', ['op' => 'AND'], ['node_a', 'node_b']);

        $this->assertSame($viaContent, $viaNodes);
    }

    public function test_for_node_rejects_non_nodes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('expects StrategyNode');

        /** @phpstan-ignore-next-line intentionally wrong child type for the test */
        $this->ids->forNode('seq', [], ['not-a-node']);
    }

    public function test_identity_is_independent_of_provenance(): void
    {
        // Two nodes with identical structure but different provenance (author,
        // timestamp) must share the same content-addressed id.
        $provA = new NodeProvenance('sc-1.0.0', [], 'alice', new \DateTimeImmutable('2026-01-01'));
        $provB = new NodeProvenance('sc-1.0.0', [], 'bob', new \DateTimeImmutable('2026-12-31'));

        $a = new ConstructedNode($this->ids, $provA, 'same');
        $b = new ConstructedNode($this->ids, $provB, 'same');

        $this->assertSame($a->nodeId(), $b->nodeId());
    }

    public function test_content_addressing_end_to_end_through_a_node(): void
    {
        $prov = new NodeProvenance('sc-1.0.0');

        $leaf = new ConstructedNode($this->ids, $prov, 'leaf');
        $parentOne = new ConstructedNode($this->ids, $prov, 'p', [$leaf]);
        $parentTwo = new ConstructedNode($this->ids, $prov, 'p', [new ConstructedNode($this->ids, $prov, 'leaf')]);

        // Structurally identical trees → identical ids at every level.
        $this->assertSame($parentOne->nodeId(), $parentTwo->nodeId());

        // Adding a child changes the parent's id (content addressing).
        $parentThree = new ConstructedNode($this->ids, $prov, 'p', [
            $leaf,
            new ConstructedNode($this->ids, $prov, 'extra'),
        ]);
        $this->assertNotSame($parentOne->nodeId(), $parentThree->nodeId());
    }
}
