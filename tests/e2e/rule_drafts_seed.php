<?php
// Drafts in every state for tests/e2e/rule_drafts_list.mjs, made through the app's own actions (throw-away database only).
use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyTestRun;

$owner = App\Models\User::first();
$sample = json_decode(file_get_contents(base_path('contracts/samples/strategy_ir_v1_london_pullback.json')), true);
$make = function (string $name, string $market = 'xau', bool $approve = true, array $over = []) use ($sample, $owner) {
    $d = LabRuleDraft::create($over + ['file_hash' => hash('sha256', $name), 'status' => 'pending', 'errors' => [], 'summary' => 'Trade the London open after a pullback.',
        'ir' => ['name' => $name, 'market' => $market] + $sample]);
    if ($approve) {
        app(DecideRuleDraft::class)->approve($d, $owner);
    }

    return $d->fresh();
};
$run = function (LabRuleDraft $d, ?array $res) {
    $r = StrategyTestRun::create(['strategy_version_id' => $d->strategy_version_id, 'market' => $d->ir['market'], 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
    if ($res) {
        app(RecordTestRun::class)->finish($r, $res);
    }
};
$inr = fn ($n, $net, $won, $cost) => ['trades' => $n, 'net_r' => null, 'win_pct' => $won, 'money' => ['trades' => $n, 'wins' => (int) round($n * $won / 100), 'net_inr' => $net, 'charges_inr' => $cost],
    'trade_list' => array_map(fn ($i) => ['entry_ms' => 1770886800000 + $i * 86400000, 'exit_ms' => 1770890400000 + $i * 86400000, 'side' => 'long', 'net_inr' => round($net / $n + 900 * sin($i * 1.7) + 500 * cos($i / 6), 2)], range(0, $n - 1))];
foreach ([['EMA 9 × 21 above EMA 200', 80, -4694, 33, 3694], ['EMA 20 cross with MACD', 94, 14915, 47, 4085], ['EMA 20 cross with MACD and ADX', 57, 9736, 47, 2264], ['MACD cross', 142, 8854, 39, 2429],
    ['Supertrend flip', 177, -2471, 35, 6971], ['Bollinger close', 187, -12743, 32, 7743], ['Trend line break', 122, -21378, 34, 23378], ['False break of a level', 116, -8257, 32, 5757],
    ['Structure continues its trend', 184, -16897, 30, 7397], ['Engulfing at the previous day high or low, both sides, all sessions', 86, 9469, 43, 3031], ['Support and resistance zone bounce', 99, -12852, 27, 3852],
    ['Order block bounce', 97, -7259, 31, 3759], ['Fibonacci pullback', 68, -6522, 29, 2522]] as [$n, $t, $net, $w, $c]) {
    $run($make($n), $inr($t, $net, $w, $c));
}
$run($make('Night test in R'), ['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5, 'verdict' => 'did_not_hold_up', 'verdict_basis' => 'net after fees -7.7R']);
$p = $make('Silver on paper', 'xag');
$run($p, $inr(41, 4120, 51, 1980));
app(ChangeStrategyStage::class)($p->version, 'xag', StrategyStage::Paper, $owner);
$run($make('London open pullback', 'cl'), null);
$make('VWAP return', 'ng');
$make('Two answers missing', 'nifty', false, ['status' => 'needs_person', 'errors' => ['target.params.level: is required for this choice', 'entry: pick a side']]);
$make('Opening range break', 'xau', false, ['source_url' => 'https://youtu.be/ci24AdpcRaA', 'request_id' => 1, 'raw' => '{"ir": {}}',
    'transcript' => [['at' => '7:06', 'text' => 'Mark the high and low of the first candle.']],
    'choices' => [['at' => 'target.params.r', 'question' => 'Target: the video says "at least 1R"', 'options' => [1, 1.5, 2], 'mark' => '9:02']]]);
$make('Traffic light, first reading', 'nifty', false, ['status' => 'rejected']);
App\Domain\PublicLab\Models\LabTestRequest::unguarded(fn () => App\Domain\PublicLab\Models\LabTestRequest::create(['url' => 'https://youtu.be/ci24AdpcRaA', 'visitor' => str_repeat('a', 64), 'status' => 'queued', 'votes' => 3]));
if (getenv('TG_E2E_STRADDLE')) {  // the strategy's screen with every number: an option rule with its trades and margins
    $legs = json_decode(file_get_contents(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
    $s = $make('NIFTY short straddle at 09:20', 'nifty', true, ['ir' => ['name' => 'NIFTY short straddle at 09:20'] + $legs, 'model' => 'builder', 'summary' => null]);
    $list = array_map(fn ($i) => ['entry_ms' => $at = 1781668200000 + $i * 86400000, 'conf_ms' => $at, 'exit_ms' => $at + 21000000, 'side' => 'long', 'entry' => 25000 + $i, 'exit' => 25010 + $i,
        'net_inr' => $n = $i % 7 < 4 ? 900 + 13 * $i : -1600 - 17 * $i, 'charges_inr' => 126.7, 'position_exit' => $n > 0 ? 'time' : 'loss_inr', 'status' => $n > 0 ? 'win' : 'loss', 'margin_inr' => 214000 + 90 * $i,
        'legs' => array_map(fn ($k) => ['n' => $k === 'CE' ? 1 : 2, 'side' => 'sell', 'kind' => $k, 'strike' => 25000.0 + 50 * intdiv($i, 5), 'qty' => 65, 'entry' => 148.6, 'exit' => $k === 'CE' ? ($n > 0 ? 119.2 : 178.35) : 141.05,
            'exit_ms' => $at + 21000000, 'atm_ref' => 25012.4 + 50 * intdiv($i, 5), 'atm_now' => 25061.75 + 50 * intdiv($i, 5)], ['CE', 'PE'])], range(0, 76));
    $net = array_sum(array_column($list, 'net_inr'));
    $run($s, ['trades' => 77, 'net_r' => null, 'win_pct' => 57.1, 'from_ms' => 1781634600000, 'to_ms' => 1792780200000, 'trade_list' => $list,
        'money' => ['trades' => 77, 'wins' => count(array_filter($list, fn ($t) => $t['net_inr'] > 0)), 'net_inr' => $net, 'charges_inr' => 9756]]);
}
if (getenv('TG_E2E_VERSIONS')) {  // one strategy changed four times (mockup 128), like the owner's NIFTY straddle of 26 Dec 2026
    $ir = ['name' => 'NIFTY 50 straddle, intraday'] + json_decode(file_get_contents(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
    $ir['setup'][0]['window'] = ['from' => '09:20', 'to' => '23:59'];
    $money = fn ($p, $l) => [['kind' => 'profit_inr', 'value' => $p], ['kind' => 'loss_inr', 'value' => $l]];
    $leg = fn ($pct) => ['stop' => ['unit' => 'pct', 'value' => $pct], 'then' => 'to_cost'];
    $v1 = $ir;
    $v1['position']['exits'] = $money(3000, 2000);
    $v2 = $v1;
    $v2['position']['leg_stop'] = ['pct' => 50, 'others_to_cost' => true];
    $v3 = $v1;
    $again = ['again' => ['how' => 'first_price', 'times' => 1, 'until' => '14:00']];
    $v3['position']['legs'][0]['exit'] = $leg(34) + $again;
    $v3['position']['legs'][1]['exit'] = $leg(50) + $again;
    $v3['position']['exits'][] = ['kind' => 'lock_inr', 'value' => 1500, 'keep' => 500];
    $v4 = $v3;
    $v4['setup'][0]['window']['from'] = '10:00';
    $v4['position']['exits'] = [...$money(1500, 1000), $v3['position']['exits'][2]];
    $v4['position']['legs'][1]['exit'] = $leg(34) + $again;
    $from = null;
    foreach ([[$v1, -180, 1500, 0], [$v2, -45, 1300, 1], [$v3, -40, 1250, 2], [$v4, -420, 900, 3]] as [$rule, $drift, $size, $k]) {
        if (getenv('TG_E2E_HELD')) {  // sold near ₹40 and held to 2 days before the expiry, like the owner's natural gas rule of 27 Dec 2026
            $rule['exit'] = [];
            $rule['position']['exits'] = [['kind' => 'before_expiry_days', 'value' => 2], ['kind' => 'lock_inr', 'value' => 2000 + 500 * $k, 'keep' => 1000]];
            foreach ([0, 1] as $i) {
                $rule['position']['legs'][$i] = ['strike' => ['rule' => 'premium', 'inr' => 40], 'exit' => ['then' => 'stay', 'stop' => ['unit' => 'pct', 'value' => 150], 'target' => ['unit' => 'pct', 'value' => 80]]] + $rule['position']['legs'][$i];
            }
        }
        $d = app(App\Domain\PublicLab\Actions\SaveBuiltRule::class)($rule, $from);
        app(DecideRuleDraft::class)->approve($d, $owner);
        $list = $moves = [];
        for ($i = 0, $day = Carbon\CarbonImmutable::parse('2026-06-17 09:20', 'Asia/Kolkata'); $i < 78; $i++, $day = $day->addWeekday()) {
            $moves[$day->toDateString()] = round(140 * sin($i * 2.3), 1);
            $n = $k === 3 && $i < 4 ? null : round($drift + $size * sin($i * 1.9 + $k / 5) - ($i > 50 ? 250 : 0), 2);
            $list[] = ['entry_ms' => $day->getTimestampMs(), 'conf_ms' => $day->getTimestampMs(), 'exit_ms' => $day->addHours(5)->getTimestampMs(), 'side' => 'long', 'entry' => 25000, 'exit' => 25010,
                'net_inr' => $n, 'charges_inr' => 126.7, 'position_exit' => $n > 0 ? 'time' : ($i % 3 ? 'loss_inr' : 'leg_stops'), 'legs' => [], 'margin_inr' => 214000];
        }
        $net = array_sum(array_column($list, 'net_inr'));
        $run($d->fresh(), ['trades' => $n = count(array_filter($list, fn ($t) => $t['net_inr'] !== null)), 'net_r' => null, 'win_pct' => 50, 'from_ms' => 1781634600000, 'to_ms' => $day->startOfDay()->getTimestampMs(), 'trade_list' => $list,
            'engine' => App\Domain\Strategy\Support\RuleEngine::version(), 'day_moves' => $moves, 'money' => ['trades' => $n, 'wins' => count(array_filter($list, fn ($t) => $t['net_inr'] > 0)), 'net_inr' => $net, 'charges_inr' => 9756]]);
        $from = $d->fresh();
    }
}
echo LabRuleDraft::count();
