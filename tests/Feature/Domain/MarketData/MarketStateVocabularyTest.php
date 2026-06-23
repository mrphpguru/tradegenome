<?php

namespace Tests\Feature\Domain\MarketData;

use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\EngineTestHelpers;
use Tests\TestCase;

/**
 * Descriptive-only guard for engine-produced evidence. State evidence must state
 * measurements, never advice, causal claims, or judgement.
 */
class MarketStateVocabularyTest extends TestCase
{
    use EngineTestHelpers;

    private const FORBIDDEN = [
        'because', 'should', 'aggressive', 'disciplined', 'favorable', 'reliable', 'guaranteed',
        'bullish', 'bearish', 'buy', 'sell', 'good', 'bad', 'will', 'reverse', 'overbought', 'oversold',
    ];

    public function test_evidence_contains_no_forbidden_vocabulary(): void
    {
        $labels = [];
        foreach (['uptrend', 'downtrend', 'range', 'squeeze', 'burst', 'choppy'] as $shape) {
            $result = $this->classify(CandleSeriesFactory::$shape(40));
            foreach ($result->primary->evidence as $evidence) {
                $labels[] = $evidence->label;
            }
        }

        $blob = strtolower(implode(' | ', $labels));
        $this->assertNotEmpty($labels);

        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsString(
                $word,
                $blob,
                "State evidence must not contain the interpretive/judgmental word '{$word}'.",
            );
        }
    }
}
