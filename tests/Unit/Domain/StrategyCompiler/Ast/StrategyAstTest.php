<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\ContainerTestNode;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\LeafTestNode;

class StrategyAstTest extends TestCase
{
    private function root(): ContainerTestNode
    {
        $prov = new NodeProvenance(StrategyCompilerConsts::COMPILER_VERSION);

        return new ContainerTestNode('root', $prov, [
            new LeafTestNode('leaf', $prov, 'v'),
        ], 'strategy');
    }

    public function test_envelope_exposes_root_and_metadata(): void
    {
        $root = $this->root();
        $ast = new StrategyAst('ast_1', StrategyCompilerConsts::COMPILER_VERSION, $root);

        $this->assertSame('ast_1', $ast->astId());
        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $ast->compilerVersion());
        $this->assertSame($root, $ast->root());
    }

    public function test_serializes_whole_tree_root_first(): void
    {
        $ast = new StrategyAst('ast_1', StrategyCompilerConsts::COMPILER_VERSION, $this->root());

        $arr = $ast->toArray();

        $this->assertSame(['ast_id', 'compiler_version', 'root'], array_keys($arr));
        $this->assertSame('ast_1', $arr['ast_id']);
        $this->assertSame('root', $arr['root']['node_id']);
        $this->assertSame('leaf', $arr['root']['children'][0]['node_id']);
        $this->assertIsString(json_encode($arr));
    }

    public function test_serialization_is_deterministic(): void
    {
        // Fixed provenance timestamp so the only thing under test is structural
        // determinism (not wall-clock created_at).
        $prov = new NodeProvenance('sc-1.0.0', [], null, new \DateTimeImmutable('2026-07-11T00:00:00+00:00'));
        $build = fn (): StrategyAst => new StrategyAst('ast_1', 'sc-1.0.0', new ContainerTestNode(
            'root',
            $prov,
            [new LeafTestNode('leaf', $prov, 'v')],
            'strategy',
        ));

        $this->assertSame($build()->toArray(), $build()->toArray());
    }
}
