<?php

namespace Tests\Feature\StrategyCompiler;

use App\Domain\StrategyCompiler\Blocks\IrHasher;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\Vocabulary;
use Tests\TestCase;

/** SB-3: the rule blocks, their checks and the plain-words sheet. */
class RuleBlocksTest extends TestCase
{
    public static function londonPullback(): array
    {
        return json_decode((string) file_get_contents(base_path('contracts/samples/strategy_ir_v1_london_pullback.json')), true);
    }

    private function errors(array $ir): array
    {
        return (new IrValidator(new Vocabulary))->validate($ir);
    }

    public function test_the_london_pullback_sample_is_a_valid_rule(): void
    {
        $this->assertSame([], $this->errors(self::londonPullback()));
    }

    public function test_other_known_strategies_fit_the_blocks(): void
    {
        $box = [
            'ir_version' => 1, 'vocabulary_version' => 1, 'key' => 'asia-box', 'name' => 'Asia box breakout',
            'market' => 'xau', 'tf' => '15m', 'tz' => 'Europe/London', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'direction_from' => 'k',
            'setup' => [
                ['id' => 'b', 'block' => 'box', 'window' => ['from' => '00:00', 'to' => '07:00']],
                ['id' => 'k', 'block' => 'break', 'window' => ['from' => '07:00', 'to' => '12:00'], 'params' => ['level' => 'b', 'by' => 'close']],
            ],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'level', 'level' => 'b.near']],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]],
            'manage' => [['block' => 'manage', 'params' => ['kind' => 'breakeven', 'at_r' => 1]]],
            'exit' => [['block' => 'time_exit', 'params' => ['at' => '16:00']]],
        ];
        $this->assertSame([], $this->errors($box));

        $sweepFvg = $box;
        $sweepFvg['key'] = 'asia-sweep-fvg';
        $sweepFvg['direction_from'] = 's';
        $sweepFvg['setup'] = [
            ['id' => 'b', 'block' => 'box', 'window' => ['from' => '00:00', 'to' => '06:00'], 'params' => ['tf' => '5m']],
            ['id' => 's', 'block' => 'sweep', 'window' => ['from' => '06:00', 'to' => '10:00'], 'params' => ['level' => 'b', 'tf' => '5m']],
            ['id' => 'g', 'block' => 'fvg', 'within_bars' => 6, 'params' => ['tf' => '5m']],
        ];
        $sweepFvg['entry'] = ['block' => 'order', 'params' => ['type' => 'limit', 'at' => 'g.mid', 'valid_bars' => 12]];
        $sweepFvg['stop'] = ['block' => 'stop', 'params' => ['at' => 'level', 'level' => 's.extreme']];
        $this->assertSame([], $this->errors($sweepFvg));
    }

    public function test_mistakes_are_named_in_plain_words(): void
    {
        $ir = self::londonPullback();
        $ir['setup'][1]['params']['of'] = 'zz';
        $ir['setup'][2]['params']['tfs'] = ['15m', '2h'];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r']];
        $ir['exit'][0]['params']['at'] = '25:00';
        $ir['entry']['block'] = 'stop';
        $ir['setup'][0]['window'] = ['from' => '07:00', 'to' => '03:00'];
        $ir['setup'][0]['colour'] = 'red';
        $errors = $this->errors($ir);

        $this->assertContains("setup[1].params.of: must name an earlier step with direction and range, e.g. 'step' or 'step.output'", $errors);
        $this->assertContains('setup[2].params.tfs: must be a list of different known timeframes', $errors);
        $this->assertContains('target.params.r: is required for this choice', $errors);
        $this->assertContains('exit[0].params.at: must be HH:MM', $errors);
        $this->assertContains("entry.block: 'stop' is a stop block, not entry", $errors);
        $this->assertContains('setup[0].window: must end after it starts on the same day', $errors);
        $this->assertContains('setup[0].colour: is not part of a step', $errors);
    }

    public function test_an_ema_touch_lists_its_candle_shapes_and_a_first_ema_step_needs_a_window(): void
    {
        $ir = self::londonPullback();
        $ir['setup'] = [['id' => 'e', 'block' => 'ema', 'params' => ['tf' => '1m', 'period' => 16, 'condition' => 'touch_with_direction', 'patterns' => ['doji', 'hammer', 'doji']]]];
        $ir['direction_from'] = 'e';
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle']];
        $errors = $this->errors($ir);

        $this->assertContains('setup[0]: the first step needs a window (from, to)', $errors);
        $this->assertContains('setup[0].params.patterns: must be a list of different choices from doji, hammer, strong, engulfing, pin, close_with_direction', $errors);

        $ir['setup'][0]['window'] = ['from' => '00:00', 'to' => '23:59'];
        $ir['setup'][0]['params']['patterns'] = ['doji', 'hammer'];
        $this->assertSame([], $this->errors($ir));
        $this->assertStringContainsString('that candle is a doji (a small body under 30% of the candle, any colour) or a hammer',
            (new IrRenderer(new Vocabulary))->text($ir));
    }

    public function test_unknown_blocks_and_missing_direction_are_refused(): void
    {
        $ir = self::londonPullback();
        $ir['setup'][2]['block'] = 'volume_profile';
        unset($ir['direction_from']);
        $errors = $this->errors($ir);

        $this->assertContains("setup[2].block: 'volume_profile' is not a known block", $errors);
        $this->assertContains("direction_from: is required when side is 'both'", $errors);
    }

    public function test_the_rule_sheet_reads_in_plain_words(): void
    {
        $text = (new IrRenderer(new Vocabulary))->text(self::londonPullback());

        $this->assertStringContainsString('XAU on 15M candles, Mon–Fri, times in London, at most 1 trade a day, direction from the trend (step 1)', $text);
        $this->assertStringContainsString('Step 2: Pullback in 07:00–08:00 London: price moves against the trend (step 1) by at least 25% of its range, without a new extreme', $text);
        $this->assertStringContainsString('on 15M + 30M, closing together', $text);
        $this->assertStringContainsString("Entry: Stop order at the signal candle's high (buy) or low (sell), valid for 2 candles", $text);
        $this->assertStringContainsString('Target: 1 R', $text);
        $this->assertStringContainsString('Exit: Out at 10:00 London', $text);
        $this->assertDoesNotMatchRegularExpression('/\{\w+\??/', $text);
    }

    public function test_every_block_renders_without_leftover_placeholders(): void
    {
        $vocab = new Vocabulary;
        foreach ($vocab->all()['blocks'] as $name => $def) {
            foreach ($def['params'] as $p => $s) {
                foreach ($s['words'] ?? [] as $value => $words) {
                    $this->assertIsString($words, "{$name}.{$p}.{$value}");
                }
            }
            $this->assertStringNotContainsString('{window}', $def['role'] === 'setup' ? '' : $def['words'], $name);
        }
    }

    public function test_the_hash_ignores_key_order_but_not_values(): void
    {
        $h = new IrHasher;
        $ir = self::londonPullback();
        $shuffled = array_reverse($ir, true);
        $this->assertSame($h->hash($ir), $h->hash($shuffled));
        $ir['target']['params']['r'] = 2;
        $this->assertNotSame($h->hash($shuffled), $h->hash($ir));
    }
}
