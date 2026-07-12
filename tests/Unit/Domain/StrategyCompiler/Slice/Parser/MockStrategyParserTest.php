<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Parser;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Slice\Ast\ComparisonNode;
use App\Domain\StrategyCompiler\Slice\Ast\ConditionNode;
use App\Domain\StrategyCompiler\Slice\Ast\EntryNode;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;
use App\Domain\StrategyCompiler\Slice\Ast\StrategyRoot;
use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Parser\UnsupportedStrategyException;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MockStrategyParserTest extends TestCase
{
    private MockStrategyParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new MockStrategyParser;
    }

    private function fixedClock(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-12T00:00:00+00:00');
    }

    public function test_parses_the_supported_sentence_into_the_expected_tree(): void
    {
        $ast = $this->parser->parse('Buy when Close > EMA(5)', $this->fixedClock());

        $this->assertInstanceOf(StrategyAst::class, $ast);

        $root = $ast->root();
        $this->assertInstanceOf(StrategyRoot::class, $root);

        $entry = $root->children()[0];
        $this->assertInstanceOf(EntryNode::class, $entry);
        $this->assertSame('buy', $entry->entryName());
        $this->assertSame('long', $entry->side());

        $condition = $entry->children()[0];
        $this->assertInstanceOf(ConditionNode::class, $condition);

        $comparison = $condition->children()[0];
        $this->assertInstanceOf(ComparisonNode::class, $comparison);
        $this->assertSame('>', $comparison->operator());

        $left = $comparison->children()[0];
        $right = $comparison->children()[1];
        $this->assertInstanceOf(MarketFieldReference::class, $left);
        $this->assertSame('close', $left->field());
        $this->assertInstanceOf(IndicatorReference::class, $right);
        $this->assertSame('ema', $right->function());
        $this->assertSame(5, $right->period());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedInputs(): array
    {
        return [
            'exact' => ['Buy when Close > EMA(5)'],
            'lowercase' => ['buy when close > ema(5)'],
            'uppercase' => ['BUY WHEN CLOSE > EMA(5)'],
            'padded + extra spaces' => ['   Buy   when   Close  >  EMA(5)   '],
        ];
    }

    #[DataProvider('acceptedInputs')]
    public function test_accepts_normalization_variants(string $input): void
    {
        $ast = $this->parser->parse($input, $this->fixedClock());
        $this->assertSame('strategy', $ast->root()->nodeType());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedInputs(): array
    {
        return [
            'empty' => [''],
            'sell' => ['Sell when Close > EMA(5)'],
            'different operator' => ['Buy when Close < EMA(5)'],
            'different period' => ['Buy when Close > EMA(10)'],
            'different field' => ['Buy when Open > EMA(5)'],
            'no spaces' => ['Buy when Close>EMA(5)'],
            'gibberish' => ['hello world'],
        ];
    }

    #[DataProvider('rejectedInputs')]
    public function test_rejects_unsupported_input(string $input): void
    {
        $this->expectException(UnsupportedStrategyException::class);
        $this->expectExceptionMessage('MVP-001 supports only');

        $this->parser->parse($input);
    }

    public function test_attaches_source_references_to_nodes(): void
    {
        $ast = $this->parser->parse('Buy when Close > EMA(5)', $this->fixedClock());

        $comparison = $ast->root()->children()[0]->children()[0]->children()[0];
        $left = $comparison->children()[0];
        $right = $comparison->children()[1];

        $leftRefs = $left->provenance()->sourceRefs();
        $rightRefs = $right->provenance()->sourceRefs();

        $this->assertCount(1, $leftRefs);
        $this->assertSame('Close', $leftRefs[0]->source());
        $this->assertSame(10, $leftRefs[0]->column()); // "Close" starts at column 10

        $this->assertSame('EMA', $rightRefs[0]->source());
        $this->assertSame(18, $rightRefs[0]->column()); // "EMA" starts at column 18
    }

    public function test_node_ids_are_deterministic_and_timestamp_independent(): void
    {
        // Same sentence, different provenance timestamps → identical node ids
        // (ids are content-addressed and exclude provenance).
        $a = $this->parser->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-01-01'));
        $b = $this->parser->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-12-31'));

        $this->assertSame($a->astId(), $b->astId());
        $this->assertSame($a->root()->nodeId(), $b->root()->nodeId());
    }

    public function test_serialization_is_byte_stable_with_a_fixed_clock(): void
    {
        $a = $this->parser->parse('Buy when Close > EMA(5)', $this->fixedClock());
        $b = $this->parser->parse('Buy when Close > EMA(5)', $this->fixedClock());

        $this->assertSame($a->toArray(), $b->toArray());
        $this->assertIsString(json_encode($a->toArray()));
    }
}
