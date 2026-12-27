<?php

// For tests/e2e/exam_days.mjs, after rule_drafts_seed.php with TG_E2E_VERSIONS=1. First call: a finished search from version 3 whose rule
// did not pass the exam, saved by hand as version 5, both with a backtest. Second call: the queued exam runs get their trades, as Sentinel would.
// TG_E2E_EXAM_DATA = a JSON file {"3": {"back": [[day, net]…], "exam": […]}, "5": {…}} draws other numbers.
use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use App\Models\User;
use Carbon\CarbonImmutable;

$data = getenv('TG_E2E_EXAM_DATA') ? json_decode(file_get_contents(getenv('TG_E2E_EXAM_DATA')), true) : null;
$made = function (string $from, int $n, callable $net) {
    $day = CarbonImmutable::parse($from);

    return array_map(fn ($i) => [$day->addWeekdays($i)->toDateString(), round($net($i), 2)], range(0, $n - 1));
};
$data ??= ['3' => ['back' => $made('2026-06-17', 78, fn ($i) => -40 + 1250 * sin($i * 1.9)), 'exam' => $made('2026-10-26', 42, fn ($i) => 220 + 1700 * sin($i * 1.3))],
    '5' => ['back' => $made('2026-06-17', 78, fn ($i) => 190 + 1100 * sin($i * 1.7)), 'exam' => $made('2026-10-26', 42, fn ($i) => 140 + 1000 * sin($i * 1.3))]];
$result = function (array $rows) {
    $list = array_map(fn ($r) => ['entry_ms' => $at = CarbonImmutable::parse($r[0].' 09:20', 'Asia/Kolkata')->getTimestampMs(), 'conf_ms' => $at, 'exit_ms' => $at + 18000000, 'side' => 'long', 'entry' => 25000, 'exit' => 25010,
        'net_inr' => $r[1], 'charges_inr' => 126.7, 'position_exit' => $r[1] > 0 ? 'time' : 'loss_inr', 'legs' => [], 'margin_inr' => 214000], $rows);
    $won = count(array_filter($rows, fn ($r) => $r[1] > 0));

    return ['trades' => count($rows), 'net_r' => null, 'win_pct' => round(100 * $won / count($rows), 1), 'from_ms' => $list[0]['entry_ms'], 'to_ms' => end($list)['exit_ms'], 'trade_list' => $list, 'engine' => RuleEngine::version(),
        'money' => ['trades' => count($rows), 'wins' => $won, 'net_inr' => array_sum(array_column($rows, 1)), 'charges_inr' => 9756]];
};
$drafts = LabRuleDraft::where('model', 'builder')->orderBy('id')->get();
$three = $drafts[2];
if (! StrategySearch::exists()) {
    $space = app(SearchSpace::class)->of($three->ir);
    $k = $space[0];
    $value = $k['at'] === 0 ? 1 : 0;
    $five = app(SaveBuiltRule::class)(SearchSpace::rule($three->ir, $space, [$k['id'] => $value]), $three);
    app(DecideRuleDraft::class)->approve($five, User::first());
    $sum = fn ($v) => array_sum(array_column($data[$v]['exam'], 1));
    StrategySearch::create(['strategy_version_id' => $three->strategy_version_id, 'market' => $three->ir['market'], 'status' => 'done', 'learn_from' => '2026-06-17', 'learn_to' => '2026-10-23', 'exam_from' => '2026-10-26', 'exam_to' => '2026-12-24',
        'tests' => 299, 'plan' => ['ir' => $three->ir, 'settings' => $space], 'result' => ['tests' => [['c' => [[$k['id'], $value]], 'r' => 1, 'n' => 9000, 'f' => 7000, 'k' => 4, 'w' => 'exam']], 'winner' => null,
            'exam' => ['from' => '2026-10-26', 'to' => '2026-12-24', 'days' => 42, 'base' => $sum('3'), 'tries' => [[0, $sum('5'), $sum('5') > $sum('3')]]]]]);
    foreach (['3' => $three, '5' => $five->fresh()] as $v => $d) {
        $run = StrategyTestRun::create(['strategy_version_id' => $d->strategy_version_id, 'market' => $d->ir['market'], 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
        app(RecordTestRun::class)->finish($run, $result($data[$v]['back']));
    }

    return;
}
foreach (StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->where('status', 'queued')->get() as $run) {
    app(RecordTestRun::class)->finish($run, $result($data[$run->strategy_version_id === $three->strategy_version_id ? '3' : '5']['exam']));
}
