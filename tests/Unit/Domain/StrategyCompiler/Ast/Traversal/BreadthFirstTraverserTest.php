<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\Traversal\BreadthFirstTraverser;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\AstTreeFixture;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\OrderRecordingVisitor;

class BreadthFirstTraverserTest extends TestCase
{
    public function test_visits_level_by_level(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new BreadthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);

        $this->assertSame(['root', 'b1', 'b2', 'l1', 'l2', 'l3'], $visitor->order());
    }

    public function test_every_node_visited_exactly_once(): void
    {
        $visitor = new OrderRecordingVisitor;
        (new BreadthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);

        $order = $visitor->order();
        $this->assertCount(6, $order);
        $this->assertSame($order, array_unique($order));
    }

    public function test_traversal_is_deterministic(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $visitor = new OrderRecordingVisitor;
            (new BreadthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);
            $this->assertSame(['root', 'b1', 'b2', 'l1', 'l2', 'l3'], $visitor->order(), "run #$i diverged");
        }
    }

    public function test_differs_from_depth_first(): void
    {
        $bfs = new OrderRecordingVisitor;
        (new BreadthFirstTraverser)->traverse(AstTreeFixture::sample(), $bfs);

        $this->assertNotSame(['root', 'b1', 'l1', 'l2', 'b2', 'l3'], $bfs->order());
    }

    public function test_traversal_does_not_mutate_the_tree(): void
    {
        $tree = AstTreeFixture::sample();
        $before = $tree->toArray();

        (new BreadthFirstTraverser)->traverse($tree, new OrderRecordingVisitor);

        $this->assertSame($before, $tree->toArray());
    }
}
