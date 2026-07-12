<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\AstAssembler;
use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;
use App\Domain\StrategyCompiler\Slice\Ast\ComparisonNode;
use App\Domain\StrategyCompiler\Slice\Ast\ConditionNode;
use App\Domain\StrategyCompiler\Slice\Ast\EntryNode;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;
use App\Domain\StrategyCompiler\Slice\Ast\StrategyRoot;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class SliceNodeTypesTest extends TestCase
{
    private NodeIdGenerator $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new NodeIdGenerator;
    }

    private function provenance(): NodeProvenance
    {
        // Fixed timestamp so serialization is deterministic across builds.
        return new NodeProvenance('sc-1.0.0', [], null, new DateTimeImmutable('2026-07-12T00:00:00+00:00'));
    }

    /**
     * Builds the target tree for "Buy when Close > EMA(5)".
     */
    private function tree(int $period = 5): StrategyRoot
    {
        $prov = $this->provenance();

        return new StrategyRoot($this->ids, $prov, [
            new EntryNode($this->ids, $prov, 'buy', 'long', [
                new ConditionNode($this->ids, $prov, [
                    new ComparisonNode($this->ids, $prov, '>', [
                        new MarketFieldReference($this->ids, $prov, 'close'),
                        new IndicatorReference($this->ids, $prov, 'ema', $period),
                    ]),
                ]),
            ]),
        ]);
    }

    public function test_nodes_expose_their_category_type_and_payload(): void
    {
        $root = $this->tree();
        $entry = $root->children()[0];
        $condition = $entry->children()[0];
        $comparison = $condition->children()[0];
        $left = $comparison->children()[0];
        $right = $comparison->children()[1];

        $this->assertInstanceOf(StrategyRoot::class, $root);
        $this->assertSame(NodeCategory::Root, $root->category());
        $this->assertSame('strategy', $root->nodeType());

        $this->assertInstanceOf(EntryNode::class, $entry);
        $this->assertSame(NodeCategory::Structural, $entry->category());
        $this->assertSame('entry', $entry->nodeType());
        $this->assertSame('buy', $entry->entryName());
        $this->assertSame('long', $entry->side());

        $this->assertInstanceOf(ConditionNode::class, $condition);
        $this->assertSame(NodeCategory::Behavioral, $condition->category());

        $this->assertInstanceOf(ComparisonNode::class, $comparison);
        $this->assertSame(NodeCategory::Expression, $comparison->category());
        $this->assertSame('>', $comparison->operator());

        $this->assertInstanceOf(MarketFieldReference::class, $left);
        $this->assertSame(NodeCategory::Reference, $left->category());
        $this->assertSame('close', $left->field());

        $this->assertInstanceOf(IndicatorReference::class, $right);
        $this->assertSame('indicator', $right->nodeType());
        $this->assertSame('ema', $right->function());
        $this->assertSame(5, $right->period());
    }

    public function test_tree_composes_in_the_expected_shape(): void
    {
        $root = $this->tree();

        $this->assertCount(1, $root->children());       // entry
        $this->assertCount(1, $root->children()[0]->children());       // condition
        $this->assertCount(1, $root->children()[0]->children()[0]->children()); // comparison
        $this->assertCount(2, $root->children()[0]->children()[0]->children()[0]->children()); // operands
        $this->assertFalse($root->children()[0]->children()[0]->children()[0]->children()[0]->hasChildren());
    }

    public function test_serialization_is_deterministic(): void
    {
        $this->assertSame($this->tree()->toArray(), $this->tree()->toArray());
        $this->assertSame($this->tree()->nodeId(), $this->tree()->nodeId());
        $this->assertIsString(json_encode($this->tree()->toArray()));
    }

    public function test_ids_are_content_addressed(): void
    {
        // Changing a leaf (the EMA period) changes the id of every ancestor.
        $five = $this->tree(5);
        $ten = $this->tree(10);

        $rightFive = $five->children()[0]->children()[0]->children()[0]->children()[1];
        $rightTen = $ten->children()[0]->children()[0]->children()[0]->children()[1];

        $this->assertNotSame($rightFive->nodeId(), $rightTen->nodeId()); // the leaf
        $this->assertNotSame($five->nodeId(), $ten->nodeId());           // the root
    }

    public function test_assembles_into_a_deterministic_strategy_ast(): void
    {
        $assembler = new AstAssembler($this->ids);

        $one = $assembler->assemble($this->tree(), 'sc-1.0.0');
        $two = $assembler->assemble($this->tree(), 'sc-1.0.0');

        $this->assertStringStartsWith('ast_', $one->astId());
        $this->assertSame($one->astId(), $two->astId());
        $this->assertSame($one->toArray(), $two->toArray());
        // The canonical serialization walks the whole slice tree, root first.
        $this->assertSame('strategy', $one->toArray()['root']['type']);
    }

    public function test_nodes_are_immutable_value_objects(): void
    {
        // Base node state is readonly; the returned children array is a value copy.
        $root = $this->tree();
        $children = $root->children();
        $children[] = new MarketFieldReference($this->ids, $this->provenance(), 'sneaky');

        $this->assertCount(1, $root->children());
        $this->assertInstanceOf(StrategyNode::class, $root);
    }
}
