<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\Traversal\DepthFirstTraverser;
use App\Domain\StrategyCompiler\Ast\Traversal\TraversalOrder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\AstTreeFixture;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\OrderRecordingVisitor;

class DepthFirstTraverserTest extends TestCase
{
    public function test_pre_order_visits_root_before_children(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new DepthFirstTraverser(TraversalOrder::PreOrder))->traverse(AstTreeFixture::sample(), $visitor);

        $this->assertSame(['root', 'b1', 'l1', 'l2', 'b2', 'l3'], $visitor->order());
    }

    public function test_post_order_visits_children_before_root(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new DepthFirstTraverser(TraversalOrder::PostOrder))->traverse(AstTreeFixture::sample(), $visitor);

        $this->assertSame(['l1', 'l2', 'b1', 'l3', 'b2', 'root'], $visitor->order());
    }

    public function test_pre_and_post_order_differ(): void
    {
        $pre = new OrderRecordingVisitor;
        $post = new OrderRecordingVisitor;
        (new DepthFirstTraverser(TraversalOrder::PreOrder))->traverse(AstTreeFixture::sample(), $pre);
        (new DepthFirstTraverser(TraversalOrder::PostOrder))->traverse(AstTreeFixture::sample(), $post);

        $this->assertNotSame($pre->order(), $post->order());
    }

    public function test_default_order_is_pre_order(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new DepthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);

        $this->assertSame('root', $visitor->order()[0]);
    }

    public function test_every_node_visited_exactly_once(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new DepthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);

        $order = $visitor->order();
        $this->assertCount(6, $order);
        $this->assertSame($order, array_unique($order));
    }

    public function test_traversal_is_deterministic(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $visitor = new OrderRecordingVisitor;
            (new DepthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);
            $this->assertSame(['root', 'b1', 'l1', 'l2', 'b2', 'l3'], $visitor->order(), "run #$i diverged");
        }
    }

    public function test_traversal_does_not_mutate_the_tree(): void
    {
        $tree = AstTreeFixture::sample();
        $before = $tree->toArray();

        (new DepthFirstTraverser)->traverse($tree, new OrderRecordingVisitor);

        $this->assertSame($before, $tree->toArray());
    }
}
