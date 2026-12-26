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
$inr = fn ($n, $net, $won, $cost) => ['trades' => $n, 'net_r' => null, 'win_pct' => $won, 'money' => ['trades' => $n, 'wins' => (int) round($n * $won / 100), 'net_inr' => $net, 'charges_inr' => $cost]];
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
echo LabRuleDraft::count();
