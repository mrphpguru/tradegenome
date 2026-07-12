<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Parser;

use App\Domain\StrategyCompiler\Ast\Construction\AstAssembler;
use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Model\SourceRef;
use App\Domain\StrategyCompiler\Slice\Ast\ComparisonNode;
use App\Domain\StrategyCompiler\Slice\Ast\ConditionNode;
use App\Domain\StrategyCompiler\Slice\Ast\EntryNode;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;
use App\Domain\StrategyCompiler\Slice\Ast\StrategyRoot;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use DateTimeImmutable;

/**
 * MockStrategyParser — the deterministic MVP-001 parser. It recognises exactly
 * one sentence, "Buy when Close > EMA(5)" (after trivial normalization:
 * trim / lowercase / collapse whitespace), and emits the slice `StrategyAst`
 * with source references attached to each node's provenance. Any other input
 * raises {@see UnsupportedStrategyException}.
 *
 * There is NO grammar, NO natural-language understanding, and NO AI — this mock
 * is the seam the roadmap replaces later (mock → Ollama → Claude → hybrid)
 * without changing anything downstream.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class MockStrategyParser
{
    /** The one supported sentence, in normalized form. */
    private const CANONICAL = 'buy when close > ema(5)';

    public function __construct(
        private readonly NodeIdGenerator $ids = new NodeIdGenerator,
    ) {}

    /**
     * @param  DateTimeImmutable|null  $timestamp  Provenance clock (injectable for deterministic
     *                                             serialization). Node ids/projections are
     *                                             timestamp-independent regardless.
     *
     * @throws UnsupportedStrategyException When the input is not the supported sentence.
     */
    public function parse(string $input, ?DateTimeImmutable $timestamp = null): StrategyAst
    {
        if ($this->normalize($input) !== self::CANONICAL) {
            throw UnsupportedStrategyException::forInput($input);
        }

        $timestamp ??= new DateTimeImmutable;

        $provenance = fn (string $snippet): NodeProvenance => new NodeProvenance(
            StrategyCompilerConsts::COMPILER_VERSION,
            [$this->sourceRef($input, $snippet)],
            null,
            $timestamp,
        );

        $close = new MarketFieldReference($this->ids, $provenance('Close'), 'close');
        $ema = new IndicatorReference($this->ids, $provenance('EMA'), 'ema', 5);
        $comparison = new ComparisonNode($this->ids, $provenance('Close > EMA(5)'), '>', [$close, $ema]);
        $condition = new ConditionNode($this->ids, $provenance('when'), [$comparison]);
        $entry = new EntryNode($this->ids, $provenance('Buy'), 'buy', 'long', [$condition]);
        $root = new StrategyRoot($this->ids, $provenance($input), [$entry]);

        return (new AstAssembler($this->ids))->assemble($root, StrategyCompilerConsts::COMPILER_VERSION);
    }

    private function normalize(string $input): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $input)));
    }

    /**
     * A 1-based, line-1 source reference for a snippet located in the raw input.
     */
    private function sourceRef(string $input, string $snippet): SourceRef
    {
        $position = stripos($input, $snippet);
        $column = $position === false ? 1 : $position + 1;

        return new SourceRef('input', 1, $column, $snippet);
    }
}
