<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Strategy\RulesetParser;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use Tests\TestCase;

class StrategyExpressibilityTest extends TestCase
{
    private function checker(): StrategyExpressibility
    {
        return new StrategyExpressibility(new RulesetParser);
    }

    public function test_supported_strategy_is_expressible(): void
    {
        $ruleset = [
            'indicators' => ['ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            'exit' => ['any' => [['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 'ema5']]]]],
        ];

        $this->assertTrue($this->checker()->check($ruleset)->ok);
    }

    public function test_unknown_indicator_is_a_gap(): void
    {
        // ORB: an opening-range indicator the engine does not implement.
        $ruleset = [
            'indicators' => ['orh' => ['fn' => 'orb_high', 'window' => 15]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'crosses_above', 'right' => 'orh']]],
        ];

        $result = $this->checker()->check($ruleset);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('orb_high', $result->reason);
    }

    public function test_undefined_series_reference_is_a_gap(): void
    {
        // references ema20 but never declares it
        $ruleset = [
            'indicators' => ['ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema20']]],
        ];

        $result = $this->checker()->check($ruleset);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('ema20', $result->reason);
    }

    public function test_atr_barrier_strategy_is_expressible(): void
    {
        $ruleset = [
            'indicators' => [
                'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                'atr14' => ['fn' => 'atr', 'period' => 14],
            ],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema20']]],
            'exit' => ['stop' => ['atr' => 'atr14', 'mult' => 2.0], 'target' => ['atr' => 'atr14', 'mult' => 3.0]],
        ];

        $this->assertTrue($this->checker()->check($ruleset)->ok);
    }
}
