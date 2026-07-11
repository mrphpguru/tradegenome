<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Construction;

use App\Domain\StrategyCompiler\Ast\Construction\AstAssembler;
use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Construction\ConstructedNode;

class AstAssemblerTest extends TestCase
{
    private NodeIdGenerator $ids;

    private AstAssembler $assembler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new NodeIdGenerator;
        $this->assembler = new AstAssembler($this->ids);
    }

    private function root(string $value = 'root'): ConstructedNode
    {
        return new ConstructedNode($this->ids, new NodeProvenance('sc-1.0.0'), $value);
    }

    public function test_assembles_envelope_with_deterministic_ast_id(): void
    {
        $root = $this->root();

        $ast = $this->assembler->assemble($root, StrategyCompilerConsts::COMPILER_VERSION);

        $this->assertSame($root, $ast->root());
        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $ast->compilerVersion());
        $this->assertStringStartsWith('ast_', $ast->astId());
        // astId is derived from the root id + compiler version.
        $this->assertSame(
            $this->ids->forAst(StrategyCompilerConsts::COMPILER_VERSION, $root->nodeId()),
            $ast->astId(),
        );
    }

    public function test_identical_trees_produce_identical_ast_ids(): void
    {
        $one = $this->assembler->assemble($this->root(), 'sc-1.0.0');
        $two = $this->assembler->assemble($this->root(), 'sc-1.0.0');

        $this->assertSame($one->astId(), $two->astId());
    }

    public function test_compiler_version_changes_ast_id(): void
    {
        $root = $this->root();
        $a = $this->assembler->assemble($root, 'sc-1.0.0');
        $b = $this->assembler->assemble($root, 'sc-2.0.0');

        $this->assertNotSame($a->astId(), $b->astId());
    }

    public function test_different_root_changes_ast_id(): void
    {
        $a = $this->assembler->assemble($this->root('a'), 'sc-1.0.0');
        $b = $this->assembler->assemble($this->root('b'), 'sc-1.0.0');

        $this->assertNotSame($a->astId(), $b->astId());
    }
}
