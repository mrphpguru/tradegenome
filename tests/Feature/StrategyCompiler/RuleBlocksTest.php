<?php

namespace Tests\Feature\StrategyCompiler;

use App\Domain\StrategyCompiler\Blocks\IrDoctor;
use App\Domain\StrategyCompiler\Blocks\IrHasher;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\RulePicture;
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

    public function test_a_stop_may_take_the_nearer_level(): void
    {
        // owner's video 2 (30 Dec 2026): a big breakout candle's stop at the range edge; the first candle must be bald
        $ir = self::londonPullback();
        $id = $ir['setup'][0]['id'];
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0, 'nearer' => $id.'.low', 'nearer_atr' => 1.5]];
        $this->assertSame([], $this->errors($ir));
        $ir['stop']['params']['nearer_atr'] = 11;
        $this->assertNotSame([], $this->errors($ir));
        $ir['stop']['params']['nearer_atr'] = 1.5;
        // and enter again after a stop, the same way: max_trades_per_day 2, max_wins 1, same_side
        $ir['max_trades_per_day'] = 2;
        $ir['day_limits'] = ['max_wins' => 1, 'same_side' => true];
        $this->assertSame([], $this->errors($ir));
        $this->assertStringContainsString('a later trade that day only the way the first one went', (new \App\Domain\StrategyCompiler\Blocks\IrRenderer(new Vocabulary))->dayLimits($ir['day_limits']));
        // session-move-1 / candle-size-1 (1 Jan 2027): the last session's move and the candle size are checks like the others
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'session_move', 'params' => ['session' => ['session:ny_0830_1530'], 'side' => 'with_direction']],
            ['block' => 'candle_size', 'params' => ['tf' => '5m', 'min_atr' => 0.8]]]]];
        $this->assertSame([], $this->errors($ir));
        $this->assertContains('ways[0].all[0].params.side: must be one of with_direction, up, down', $this->errors(array_replace_recursive($ir, ['ways' => [['all' => [['params' => ['side' => 'sideways']]]]]])));
        unset($ir['ways']);
        $ir['day_limits']['same_side'] = 'yes';
        $this->assertContains('day_limits.same_side: is true or left out', $this->errors($ir));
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
        $this->assertContains('setup[0].params.patterns: must be a list of different choices from doji, hammer, strong, engulfing, pin, close_with_direction, bald', $errors);

        $ir['setup'][0]['window'] = ['from' => '00:00', 'to' => '23:59'];
        $ir['setup'][0]['params']['patterns'] = ['doji', 'hammer'];
        $this->assertSame([], $this->errors($ir));
        $this->assertStringContainsString('that candle is a doji (a small body under 30% of the candle, any colour) or a hammer',
            (new IrRenderer(new Vocabulary))->text($ir));
    }

    /** Draft 11 (owner 17 Dec 2026, "How I trade Asia session"): the AI pointed at a box it never added. */
    public static function asiaSweep(): array
    {
        return ['ir_version' => 1, 'vocabulary_version' => 1, 'key' => 'asia-session', 'name' => 'How I trade Asia session', 'market' => 'xau',
            'tf' => '1m', 'tz' => 'America/New_York', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'max_trades_per_day' => 5, 'side' => 'both',
            'direction_from' => 's',
            'setup' => [['id' => 's', 'block' => 'sweep', 'window' => ['from' => '18:00', 'to' => '19:00'], 'params' => ['tf' => '1m', 'level' => 'box.high']]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle', 'offset_pts' => 0, 'valid_bars' => 1]],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'level', 'level' => 'box.low']], 'manage' => [], 'exit' => []];
    }

    public function test_a_check_says_what_is_wrong_in_plain_words_and_fixes_a_missing_step(): void
    {
        $v = new IrValidator(new Vocabulary);
        $doc = new IrDoctor(new Vocabulary);
        $ir = self::asiaSweep();
        $checks = $doc->diagnose($ir, $v->validate($ir));

        $this->assertCount(2, $checks);
        $this->assertSame('Step 1 (Sweep) points at “box.high”, but there is no Box step called “box” above it.', $checks[0]['text']);
        $this->assertSame('f-ir-setup-0-params-level', $checks[0]['field']);
        $this->assertMatchesRegularExpression('/^Add a Box step for 18:00–19:00 \((04:30–05:30|03:30–04:30) IST\) as step 1; the Sweep then looks from 19:00 to 23:00$/', $checks[0]['fix']['label']);
        $this->assertSame('f-ir-target-params-level', $checks[1]['field']);

        $fixed = $doc->apply($ir, $checks[0]['fix']);
        $this->assertSame([], $v->validate($fixed));
        $this->assertSame(['box', 's'], array_column($fixed['setup'], 'id'));
        $this->assertSame(['from' => '18:00', 'to' => '19:00'], $fixed['setup'][0]['window']);
        $this->assertSame(['from' => '19:00', 'to' => '23:00'], $fixed['setup'][1]['window']);

        $late = $fixed;
        $late['setup'] = array_reverse($late['setup']);
        $c = $doc->diagnose($late, $v->validate($late))[0];
        $this->assertSame('Move step 2 (Box) up, before step 1 (sweep)', $c['fix']['label']);
        $this->assertSame(['box', 's'], array_column($doc->apply($late, $c['fix'])['setup'], 'id'));
    }

    public function test_the_rule_picture_draws_each_step_and_marks_what_is_missing(): void
    {
        $pic = (new RulePicture(new Vocabulary))->picture(self::asiaSweep());
        $words = array_column(array_filter($pic['shapes'], fn ($s) => $s['t'] === 'text'), 's');
        $this->assertTrue($pic['missing']);
        $this->assertSame('sell', $pic['side']);
        $this->assertContains('missing “box”', $words);
        $this->assertContains('target ?', $words);

        $doc = new IrDoctor(new Vocabulary);
        $ir = self::asiaSweep();
        $fixed = $doc->apply($ir, $doc->diagnose($ir, (new IrValidator(new Vocabulary))->validate($ir))[0]['fix']);
        $pic = (new RulePicture(new Vocabulary))->picture($fixed);
        $words = array_column(array_filter($pic['shapes'], fn ($s) => $s['t'] === 'text'), 's');
        $this->assertFalse($pic['missing']);
        $this->assertContains('box high', $words);
        $this->assertContains('pokes above, closes back inside', $words);
        $this->assertContains('target', $words);
        $this->assertSame(['1', '2'], array_values(array_column(array_filter($pic['shapes'], fn ($s) => $s['t'] === 'num'), 's')));
        foreach (['london' => self::londonPullback()] as $ir) {
            $this->assertNotEmpty((new RulePicture(new Vocabulary))->picture($ir)['shapes']);
        }
    }

    public function test_a_step_can_use_a_named_session_of_its_market(): void
    {
        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [
            ['id' => 'box', 'block' => 'box', 'window' => ['session' => 'pre_tokyo'], 'params' => ['tf' => '1m']],
            ['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'tokyo_ib', 'minutes' => 90], 'params' => ['tf' => '1m', 'level' => 'box.high']],
        ];
        $this->assertSame([], $v->validate($ir));
        $words = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('Pre-Tokyo range (Globex range) (now 18:00–', $words);
        $this->assertStringContainsString('Tokyo initial balance (90 min) (now ', $words);
        $pic = (new RulePicture(new Vocabulary))->picture($ir);
        $this->assertContains('Pre-Tokyo range (Globex range)', array_column(array_filter($pic['shapes'], fn ($s) => $s['t'] === 'text'), 's'));

        $bad = $ir;
        $bad['setup'][0]['window'] = ['session' => 'nse_ib'];
        $bad['setup'][1]['window'] = ['session' => 'asia', 'minutes' => 30];
        $errors = $v->validate($bad);
        $this->assertContains("setup[0].window: 'nse_ib' is not a session of this market", $errors);
        $this->assertNotContains('setup[1].window.minutes: must be 5–1440 minutes', $errors);  // 28 Dec 2026: the first 30 minutes of Asia
        $this->assertStringContainsString('Asian / Tokyo, its first 3 hours (now 19:00–22:00 New York', \App\Domain\MarketData\Sessions\SessionCatalog::words(['session' => 'asia', 'minutes' => 180], 'America/New_York'));
        $bad['setup'][1]['window'] = ['session' => 'asia', 'minutes' => 2];
        $this->assertContains('setup[1].window.minutes: must be 5–1440 minutes', $v->validate($bad));
        $nifty = $ir;
        $nifty['market'] = 'nifty';
        $nifty['setup'][0]['window'] = ['session' => 'nse_ib'];
        $nifty['setup'][1]['window'] = ['session' => 'nse_day'];
        $this->assertSame([], $v->validate($nifty));
    }

    public function test_a_rule_can_point_at_a_global_level(): void
    {
        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'asia'], 'params' => ['tf' => '1m', 'level' => 'lvl:prev:ny_cash']]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'level', 'level' => 'lvl:prev:ny_cash.low']];
        $this->assertSame([], $v->validate($ir));
        $words = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('trades past the previous New York cash session (stocks)', $words);
        $this->assertStringContainsString("Target: The previous New York cash session (stocks)'s low", $words);
        $texts = array_column(array_filter((new RulePicture(new Vocabulary))->picture($ir)['shapes'], fn ($s) => $s['t'] === 'text'), 's');
        $this->assertContains('Previous New York cash session (stocks) high', $texts);
        $this->assertNotContains('target ?', $texts);

        $bad = $ir;
        $bad['setup'][0]['params']['level'] = 'lvl:prev:nse_ib';
        $bad['target']['params']['level'] = 'lvl:yesterday.low';
        $errors = $v->validate($bad);
        $this->assertContains("setup[0].params.level: must name an earlier step with high and low, e.g. 'step' or 'step.output'", $errors);
        $this->assertContains("target.params.level: must name an earlier step, e.g. 'step' or 'step.output'", $errors);
        $this->assertArrayHasKey('lvl:prev_day.high', \App\Domain\StrategyCompiler\Blocks\LevelRegistry::options('xau', true, ['high', 'low']));
        $this->assertArrayNotHasKey('lvl:prev:nse_ib.high', \App\Domain\StrategyCompiler\Blocks\LevelRegistry::options('xau', true, ['high', 'low']));
    }

    public function test_mark_levels_names_each_session_and_any_of_them_can_be_swept(): void
    {
        // owner 18 Dec 2026: "it must mark Globex and Tokyo IB" (SB-4)
        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [['id' => 'm', 'block' => 'marks', 'params' => ['items' => ['session:pre_tokyo', 'session:tokyo_ib', 'lvl:prev_day']]],
            ['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'asia'], 'params' => ['tf' => '1m', 'level' => 'm']]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'level', 'level' => 'm.far']];
        $this->assertSame([], $v->validate($ir));

        $words = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertMatchesRegularExpression("/Step 1: Mark levels: today's Pre-Tokyo range \\(Globex range\\) \\(now 18:00–(19|20):00 New York = 0[34]:30–05:30 IST\\), today's Tokyo initial balance/", $words);
        $this->assertStringContainsString('and the previous trading day', $words);
        $this->assertStringContainsString('trades past any level marked in step 1', $words);
        $this->assertStringContainsString('Target: The far side of the marked level that step used (step 1)', $words);

        $texts = array_column(array_filter((new RulePicture(new Vocabulary))->picture($ir)['shapes'], fn ($s) => $s['t'] === 'text'), 's');
        $this->assertContains('1 Pre-Tokyo range (Globex range)', $texts);
        $this->assertContains('2 Tokyo initial balance', $texts);
        $this->assertContains('Previous trading day high / low', $texts);
        $this->assertNotContains('target ?', $texts);

        $bad = $ir;
        $bad['setup'][0]['params']['items'] = ['session:nse_ib', 'session:nope'];
        $bad['setup'][0]['window'] = ['session' => 'asia'];
        $errors = $v->validate($bad);
        $this->assertContains('setup[0].params.items: must tick 1–6 different sessions or levels of this market', $errors);
        $this->assertContains('setup[0]: marks its sessions at their own times; it takes no window', $errors);
    }

    public function test_the_mark_library_names_marks_like_sentinel(): void
    {
        // THUMB RULE SC-1 R18 (owner 19 Dec 2026): one catalog, the same answers as bots/tradegenome_sentinel/marks
        // (tests/test_sentinel_marks.py checks the same items)
        $M = \App\Domain\StrategyCompiler\Blocks\MarkCatalog::class;
        foreach (['open:day' => true, 'open:week' => true, 'open:month' => true, 'open:year' => false, 'round:50' => true,
            'round:0.25' => true, 'round:-5' => false, 'round:x' => false, 'session:tokyo_ib' => true, 'session:nse_ib' => false,
            'lvl:prev_day' => true, 'vwap:session' => false, 'nope:1' => false] as $item => $ok) {
            $this->assertSame($ok, $M::valid($item, 'xau'), $item);
        }
        $this->assertTrue($M::valid('session:nse_ib', 'nifty'));
        $this->assertSame("this week's open", $M::name('open:week'));
        $this->assertSame('round numbers (every 50)', $M::name('round:50'));
        $this->assertSame('Pre-Tokyo range (Globex range)', $M::name('session:pre_tokyo'));
        // 28 Dec 2026 (owner: every new piece in the library for the whole project): opening gaps NDOG / NWOG
        $this->assertTrue($M::valid('gap:day', 'xau') && $M::valid('gap:week', 'nifty') && ! $M::valid('gap:month', 'xau'));
        $this->assertSame("today's opening gap", $M::name('gap:day'));
        $this->assertArrayHasKey('gap:week', $M::options('xau')['Open lines and opening gaps']);
        $ids = array_column($M::catalog()['marks'], 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame(['every 50', 'every 100', 'every 500'], array_values($M::options('nifty')['Round numbers']));

        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [['id' => 'm', 'block' => 'marks', 'params' => ['items' => ['open:day', 'round:50']]],
            ['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'asia'], 'params' => ['tf' => '1m', 'level' => 'm']]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $this->assertSame([], $v->validate($ir));
        $this->assertStringContainsString("Mark levels: today's open and round numbers (every 50)", (new IrRenderer(new Vocabulary))->text($ir));
        $texts = array_column(array_filter((new RulePicture(new Vocabulary))->picture($ir)['shapes'], fn ($s) => $s['t'] === 'text'), 's');
        $this->assertContains("Today's open", $texts);
        $this->assertContains('Round numbers (every 50)', $texts);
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

    public function test_a_v2_rule_trades_option_legs_from_the_libraries(): void
    {
        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [
            ['id' => 'box', 'block' => 'box', 'window' => ['session' => 'nse_ib'], 'params' => ['tf' => '1m']],
            ['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'nse_day'], 'params' => ['tf' => '1m', 'level' => 'box.high']],
        ];
        $ir['market'] = 'nifty';
        $ir['ir_version'] = 2;
        $ir['position'] = ['instrument' => 'options', 'underlying' => 'nifty', 'template' => 'iron_condor',
            'legs' => OptionCatalog::template('iron_condor')['legs'], 'exits' => [['kind' => 'loss_inr', 'value' => 3000]]];
        $this->assertSame([], $v->validate($ir));

        $lines = (new IrRenderer(new Vocabulary))->lines($ir);
        $parts = array_column($lines, 'part');
        $at = array_search('position', $parts, true);
        $this->assertNotFalse($at);
        $this->assertSame('entry', $parts[$at + 1]);
        $text = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('What you trade:', $text);
        $this->assertStringContainsString('Out when the whole position loses ₹3000', $text);

        $old = $ir;
        $old['ir_version'] = 1;
        $this->assertContains('ir_version: must be 2 for a rule that trades option legs', $v->validate($old));

        $bad = $ir;
        $bad['position']['legs'][0]['strike'] = ['rule' => 'atm', 'n' => 99];
        $bad['position']['exits'] = [['kind' => 'loss_dollars', 'value' => 5]];
        $this->assertNotSame([], $v->validate($bad));

        $straddle = json_decode((string) file_get_contents(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $this->assertSame([], $v->validate($straddle));
        $words = (new IrRenderer(new Vocabulary))->text($straddle);
        $this->assertStringContainsString('no direction needed: each leg keeps its own type', $words);
        $this->assertStringContainsString("Entry: At the signal candle's close\n", $words);
        $this->assertStringContainsString('At a time: 5 minutes after the start of NSE trading day', $words);

        $chart = self::asiaSweep();
        $chart['stop']['params']['at'] = 'none';
        $this->assertContains("stop.params.at: 'none' needs an option position: a chart trade needs a stop", $v->validate($chart));
    }

    public function test_range_size_and_zones_made_in_a_session_are_valid_rule_pieces(): void
    {
        // owner 28 Dec 2026, the 5 videos: "skip a too wide or too small Asian range"; "order blocks formed in the pre-Asian range"
        $v = new IrValidator(new Vocabulary);
        $ir = self::asiaSweep();
        $ir['setup'] = [['id' => 'z', 'block' => 'zone', 'window' => ['session' => 'asia'],
            'params' => ['tf' => '5m', 'what' => 'bounce', 'zone' => 'order_block', 'touches' => 2, 'swing' => 5, 'formed_in' => ['session:pre_tokyo']]]];
        $ir['direction_from'] = 'z';
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'range_size', 'params' => ['range' => ['session:asia'], 'tf' => '15m', 'period' => 14, 'min_atr' => 0.5, 'max_atr' => 6]]]]];
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $this->assertSame([], $v->validate($ir));
        $words = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('only zones made in today', $words);
        $this->assertStringContainsString('is between 0.5 and 6 times the 15M ATR(14)', $words);
        $bias = $ir;  // 28 Dec 2026: Sentinel's bias decides the way (owner "we will use that here to decide")
        $bias['ways'][0]['all'][] = ['block' => 'bias_side', 'params' => ['side' => 'with_direction']];
        $this->assertSame([], $v->validate($bias));
        $this->assertStringContainsString("Sentinel's bias (4H, 1H, 30M and 15M, more than half agreeing) is on the trade's way", (new IrRenderer(new Vocabulary))->text($bias));  // 29 Dec 2026: words name the voting timeframes
        $bad = $ir;
        $bad['ways'][0]['all'][0]['params']['range'] = ['session:asia', 'lvl:prev_day'];
        $this->assertNotSame([], $v->validate($bad));
    }

    public function test_the_rule_sheet_reads_in_plain_words(): void
    {
        $text = (new IrRenderer(new Vocabulary))->text(self::londonPullback());
        $this->assertMatchesRegularExpression('/Pullback in 07:00–08:00 London \((12:30–13:30|11:30–12:30) IST\)/', $text);  // owner 17 Dec: IST beside every time
        $text = preg_replace('/ \(\d\d:\d\d(–\d\d:\d\d)? IST\)/', '', $text);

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

    public function test_a_start_says_its_own_window_when_its_words_do_not(): void
    {
        // 29 Dec 2026, video 84: a level start in London read without London
        $ir = self::londonPullback();
        $ir['setup'] = [['id' => 'lvl', 'block' => 'level', 'window' => ['session' => 'london'],
            'params' => ['tf' => '5m', 'what' => 'bounce', 'items' => ['session:asia'], 'confirm' => 'first']]];
        $ir['direction_from'] = 'lvl';
        $text = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertMatchesRegularExpression('/Step 1: Level: .*Asian.*, during London/', $text);
        $this->assertMatchesRegularExpression('/^Start when price touches a level.*Asian.*high and low, during London/', (new IrRenderer(new Vocabulary))->trigger($ir, true)['start']);
        unset($ir['setup'][0]['window']);
        $this->assertStringNotContainsString('during', (new IrRenderer(new Vocabulary))->text($ir));
    }

    public function test_rsi_band_and_stop_after_a_win(): void
    {
        // 29 Dec 2026, video 84: "RSI 30 to 35 for buys", "once 1:2 is hit, no more trades"
        $ir = self::londonPullback();
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'rsi_band', 'params' => ['tf' => '5m', 'period' => 14, 'low' => 30, 'high' => 35, 'mirror' => true]]]]];
        $ir['day_limits'] = ['max_wins' => 1];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $text = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('RSI(14) is between 30 and 35, turned over for sells (100 minus)', $text);
        $this->assertStringContainsString('no new trade after 1 winning trade that day', (new IrRenderer(new Vocabulary))->trigger($ir, true)['guard']);
        $this->assertContains('day_limits.max_wins: must be a whole number 1–20', app(IrValidator::class)->validate(['day_limits' => ['max_wins' => 0]] + $ir));
        $ir['day_limits'] = ['max_loss_r' => 3];  // "Lost 3 × your risk today" (29 Dec 2026)
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $this->assertStringContainsString("no new trade once the day's trades have lost 3 × the risk of one trade after charges", (new IrRenderer(new Vocabulary))->trigger($ir, true)['guard']);
        $this->assertContains('day_limits.max_loss_r: must be a number of R from 0.5 to 20', app(IrValidator::class)->validate(array_replace($ir, ['day_limits' => ['max_loss_r' => 0.2]])));
    }

    public function test_room_to_the_next_level(): void
    {
        // room-1, 29 Dec 2026 (video 85; owner: Sentinel's liquidity levels too)
        $ir = self::londonPullback();
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'room_to_level', 'params' => ['items' => ['liq:4h', 'lvl:prev_day'], 'of' => 'target', 'min_r' => 2]]]]];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $text = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString("in the trade's way is at least the target's distance from the entry", $text);
        $ir['ways'][0]['all'][0]['params']['of'] = 'fixed';
        $this->assertStringContainsString('is at least 2 R from the entry', (new IrRenderer(new Vocabulary))->text($ir));
        $this->assertTrue(\App\Domain\StrategyCompiler\Blocks\MarkCatalog::valid('liq:all', 'ng'));
        $this->assertFalse(\App\Domain\StrategyCompiler\Blocks\MarkCatalog::valid('liq:all', 'mcx_gold'));
        $this->assertArrayHasKey("Sentinel's liquidity levels", \App\Domain\StrategyCompiler\Blocks\MarkCatalog::roomOptions('xau'));
        $this->assertArrayNotHasKey("Sentinel's liquidity levels", \App\Domain\StrategyCompiler\Blocks\MarkCatalog::roomOptions('mcx_gold'));
        $this->assertArrayNotHasKey("Sentinel's liquidity levels", \App\Domain\StrategyCompiler\Blocks\MarkCatalog::options('xau'));
    }

    public function test_the_bias_check_names_its_timeframes_and_not_against(): void
    {
        // bias-tfs-1, 29 Dec 2026 (owner: "let's video decide or need person")
        $ir = self::londonPullback();
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'bias_side', 'params' => ['side' => 'with_direction']]]]];
        $this->assertSame([], app(IrValidator::class)->validate($ir));  // a rule saved before keeps working: Sentinel's usual four, with
        $this->assertStringContainsString("Sentinel's bias (4H, 1H, 30M and 15M, more than half agreeing) is on the trade's way", (new IrRenderer(new Vocabulary))->text($ir));
        $ir['ways'][0]['all'][0]['params'] += ['mode' => 'not_against', 'frames' => '1d', 'agree' => 'majority'];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $this->assertStringContainsString("Sentinel's bias (Daily, more than half agreeing) is not against the trade's way", (new IrRenderer(new Vocabulary))->text($ir));
    }

    public function test_the_entry_can_wait_for_a_smaller_timeframe(): void
    {
        // mtf-entry-1, 29 Dec 2026 (owner: "signal in one time frame, entry exit on another … any time frame")
        $ir = self::londonPullback();  // 15M rule
        $ir['entry']['params'] += ['wait_tf' => '3m', 'confirm' => 'engulfing', 'within_min' => 20];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $this->assertStringContainsString('first, within 20 minutes of the start, a 3M candle must confirm: an engulfing candle (it becomes the signal candle)', (new IrRenderer(new Vocabulary))->text($ir));
        $ir['entry']['params']['wait_tf'] = '1h';
        $this->assertContains("entry.params.wait_tf: must be a smaller timeframe than the rule's 15M signal", app(IrValidator::class)->validate($ir));
        $ir['entry']['params']['wait_tf'] = 'none';
        $this->assertStringNotContainsString('must confirm', (new IrRenderer(new Vocabulary))->text($ir));
    }

    public function test_exits_name_their_own_timeframe(): void
    {
        // mtf-exit-1, 29 Dec 2026
        $ir = self::londonPullback();
        $ir['exit'] = [['block' => 'candle_exit', 'params' => ['tf' => '1h', 'line' => 'ema', 'period' => 20]]];
        $ir['manage'] = [['block' => 'manage', 'params' => ['kind' => 'trail_atr', 'atr_mult' => 2, 'tf' => '5m']]];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $text = (new IrRenderer(new Vocabulary))->text($ir);
        $this->assertStringContainsString('Out when a 1H candle closes against the trade past the EMA 20', $text);
        $this->assertStringContainsString('Trail the stop 2 ATR behind on 5M candles', $text);
    }

    public function test_a_chart_rule_gets_search_settings_from_its_own_blocks(): void
    {
        // 30 Dec 2026 (owner: "Find better version is not ready" for video rules): only the blocks the rule uses are tried
        $ir = self::asiaSweep();
        $ir['tf'] = '5m';
        $ir['setup'] = [['id' => 's', 'block' => 'level', 'window' => ['session' => 'london'], 'params' => ['tf' => '5m', 'what' => 'sweep', 'items' => ['session:asia'], 'confirm' => 'first']]];
        $ir['direction_from'] = 's';
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'bias_side', 'params' => ['side' => 'with_direction']], ['block' => 'candle_side', 'params' => ['tf' => '5m', 'what' => 'turn', 'side' => 'with_direction']]]]];
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $space = app(\App\Domain\StrategyCompiler\Blocks\SearchSpace::class)->of($ir);
        $ids = array_column($space, 'id');
        // 1 Jan 2027 (owner: "work like a data scientist"): the start's own settings and trades a day too; choices carry no neighbours
        $this->assertSame(['target_r', 'stop_at', 'check_0_bias_side', 'check_0_candle_side', 'start_what', 'start_tf', 'start_window', 'breakeven', 'side', 'trades_day', 'entry_tf'], $ids);
        $this->assertSame(['stop_at', 'check_0_bias_side', 'check_0_candle_side', 'start_what', 'start_window', 'side', 'entry_tf'], array_column(array_filter($space, fn ($s) => $s['choice'] ?? false), 'id'));
        $this->assertNotContains('check_0_range_size', $ids);  // a block the rule does not use is never tried
        $bias = $space[2];
        $this->assertSame('as in the rule', $bias['values'][$bias['at']]['label']);
        $off = \App\Domain\StrategyCompiler\Blocks\SearchSpace::apply($ir, $bias['values'][1]['ops']);
        $this->assertSame(['candle_side'], array_column($off['ways'][0]['all'], 'block'));
        $this->assertSame(2.0, (float) $space[0]['values'][$space[0]['at']]['ops'][0]['set']);
        foreach ($space as $s) {
            foreach ($s['values'] as $v) {
                $this->assertSame([], app(IrValidator::class)->validate(\App\Domain\StrategyCompiler\Blocks\SearchSpace::apply($ir, $v['ops'])), $s['id'].' '.$v['label']);
            }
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
