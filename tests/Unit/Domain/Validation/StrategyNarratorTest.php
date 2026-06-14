<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Strategy\RulesetParser;
use App\Domain\Validation\Strategy\StrategyNarrator;
use Tests\TestCase;

class StrategyNarratorTest extends TestCase
{
    private function narrator(): StrategyNarrator
    {
        return new StrategyNarrator(new RulesetParser);
    }

    public function test_narrates_the_ema_triple_trend(): void
    {
        $ruleset = [
            'indicators' => [
                'ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5],
                'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
            ],
            'entry' => ['all' => [
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema20'],
            ]],
            'exit' => ['any' => [
                ['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 'ema5']]],
            ]],
        ];

        $n = $this->narrator()->narrate($ruleset);

        $this->assertSame('Long (buys)', $n->direction);
        $this->assertContains('ema5 = EMA(close, 5)', $n->indicators);
        $this->assertSame('ALL', $n->entryMode);
        $this->assertContains('close > ema5', $n->entryLines);
        $this->assertSame(['Signal: 2 consecutive bars where close < ema5'], $n->exitLines);
    }

    public function test_narrates_atr_barriers_and_short_direction(): void
    {
        $ruleset = [
            'direction' => 'bear',
            'indicators' => ['atr14' => ['fn' => 'atr', 'period' => 14]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]],
            'exit' => ['stop' => ['atr' => 'atr14', 'mult' => 2.0], 'target' => ['pct' => 1.5], 'time' => ['bars' => 10]],
        ];

        $n = $this->narrator()->narrate($ruleset);

        $this->assertSame('Short (sells)', $n->direction);
        $this->assertContains('atr14 = ATR(14)', $n->indicators);
        $this->assertContains('close < 100', $n->entryLines);
        $this->assertSame(['Stop: 2× atr14', 'Target: 1.5% from entry', 'Time: exit after 10 bars'], $n->exitLines);
    }

    public function test_no_exit_rules_is_narrated(): void
    {
        $ruleset = ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]];

        $this->assertSame(['No exit rules — the position stays open'], $this->narrator()->narrate($ruleset)->exitLines);
    }
}
