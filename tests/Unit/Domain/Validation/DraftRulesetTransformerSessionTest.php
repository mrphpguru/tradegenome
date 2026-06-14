<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Strategy\DraftRulesetTransformer;
use Tests\TestCase;

/** Session timing is a clock in the UI; this proves it compiles to `time` HHMM gates. */
class DraftRulesetTransformerSessionTest extends TestCase
{
    private function transform(array $rules): array
    {
        return (new DraftRulesetTransformer)->toEngineRuleset($rules, 'bull');
    }

    public function test_enter_after_is_anded_onto_an_all_entry(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'all', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            'session' => ['enterAfter' => '09:30'],
        ]);

        $this->assertSame([
            ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
            ['left' => 'time', 'op' => 'gte', 'right' => 930],
        ], $out['entry']['all']);
    }

    public function test_no_entry_after_compiles_to_a_lte_gate(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'all', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            'session' => ['noEntryAfter' => '14:45'],
        ]);

        $this->assertContains(['left' => 'time', 'op' => 'lte', 'right' => 1445], $out['entry']['all']);
    }

    public function test_any_entry_is_wrapped_so_the_time_gate_always_holds(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'any', 'conditions' => [
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
                ['left' => 'rsi14', 'op' => 'gt', 'right' => 60],
            ]],
            'session' => ['enterAfter' => '09:30'],
        ]);

        // (any of the user conditions) AND time >= 930
        $this->assertArrayHasKey('all', $out['entry']);
        $this->assertArrayHasKey('any', $out['entry']['all'][0]);
        $this->assertSame(['left' => 'time', 'op' => 'gte', 'right' => 930], $out['entry']['all'][1]);
    }

    public function test_square_off_or_folds_into_the_exit_signal(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'all', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            'exit' => ['signal' => ['mode' => 'any', 'conditions' => [
                ['left' => 'close', 'op' => 'lt', 'right' => 'ema5', 'consecutive' => true, 'bars' => 2],
            ]]],
            'session' => ['squareOffAt' => '15:15'],
        ]);

        // existing exit signal OR'd with the square-off time
        $this->assertArrayHasKey('any', $out['exit']['signal']);
        $this->assertCount(2, $out['exit']['signal']['any']);
        $this->assertSame(['left' => 'time', 'op' => 'gte', 'right' => 1515], $out['exit']['signal']['any'][1]);
    }

    public function test_square_off_with_no_other_exit_creates_a_signal(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'all', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            'session' => ['squareOffAt' => '15:15'],
        ]);

        $this->assertSame(['any' => [['left' => 'time', 'op' => 'gte', 'right' => 1515]]], $out['exit']['signal']);
    }

    public function test_no_session_leaves_the_ruleset_untouched(): void
    {
        $out = $this->transform([
            'entry' => ['mode' => 'all', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
        ]);

        $this->assertSame(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]], $out['entry']);
        $this->assertArrayNotHasKey('exit', $out);
    }
}
