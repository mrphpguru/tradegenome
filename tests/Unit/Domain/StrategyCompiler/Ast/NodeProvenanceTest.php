<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Model\SourceRef;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use DateTimeImmutable;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;

class NodeProvenanceTest extends TestCase
{
    public function test_exposes_all_fields(): void
    {
        $now = new DateTimeImmutable('2026-07-11T10:00:00+00:00');
        $refs = [new SourceRef('strat.pine', 3, 1, 'close > open')];

        $prov = new NodeProvenance(
            compilerVersion: StrategyCompilerConsts::COMPILER_VERSION,
            sourceRefs: $refs,
            author: 'carol@tradegenome.test',
            createdAt: $now,
            derivedFrom: ['node_a', 'input_1'],
        );

        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $prov->compilerVersion());
        $this->assertSame($refs, $prov->sourceRefs());
        $this->assertSame('carol@tradegenome.test', $prov->author());
        $this->assertSame($now, $prov->createdAt());
        $this->assertSame(['node_a', 'input_1'], $prov->derivedFrom());
    }

    public function test_defaults_are_sane(): void
    {
        $prov = new NodeProvenance('sc-1.0.0');

        $this->assertSame([], $prov->sourceRefs());
        $this->assertNull($prov->author());
        $this->assertSame([], $prov->derivedFrom());
        $this->assertInstanceOf(DateTimeImmutable::class, $prov->createdAt());
    }

    public function test_serialization_is_canonical(): void
    {
        $now = new DateTimeImmutable('2026-07-11T10:00:00+00:00');
        $prov = new NodeProvenance('sc-1.0.0', [new SourceRef('a.txt', 1, 1)], 'u@x', $now, ['n1']);

        $arr = $prov->toArray();

        $this->assertSame('sc-1.0.0', $arr['compiler_version']);
        $this->assertCount(1, $arr['source_refs']);
        $this->assertSame('a.txt', $arr['source_refs'][0]['file']);
        $this->assertSame('u@x', $arr['author']);
        $this->assertSame($now->format(DateTimeInterface::ATOM), $arr['created_at']);
        $this->assertSame(['n1'], $arr['derived_from']);
        $this->assertIsString(json_encode($arr));
    }
}
