<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\Traversal\BreadthFirstTraverser;
use App\Domain\StrategyCompiler\Ast\Traversal\CountingVisitor;
use App\Domain\StrategyCompiler\Ast\Traversal\DepthFirstTraverser;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\AstTreeFixture;

class CountingVisitorTest extends TestCase
{
    public function test_counts_nodes_by_type(): void
    {
        $visitor = new CountingVisitor;
        (new DepthFirstTraverser)->traverse(AstTreeFixture::sample(), $visitor);

        $this->assertSame(6, $visitor->total());
        $this->assertSame(['test_container' => 3, 'test_leaf' => 3], $visitor->countsByType());
        $this->assertSame(3, $visitor->countOf('test_leaf'));
        $this->assertSame(0, $visitor->countOf('unknown'));
    }

    public function test_count_is_independent_of_traversal_order(): void
    {
        $dfs = new CountingVisitor;
        $bfs = new CountingVisitor;
        (new DepthFirstTraverser)->traverse(AstTreeFixture::sample(), $dfs);
        (new BreadthFirstTraverser)->traverse(AstTreeFixture::sample(), $bfs);

        $this->assertSame($dfs->total(), $bfs->total());
        $this->assertSame($dfs->countsByType(), $bfs->countsByType());
    }
}
