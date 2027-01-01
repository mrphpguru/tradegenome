<?php

namespace App\Domain\Strategy\Support;

use App\Domain\PublicLab\Support\ExamWindow;
use App\Domain\Strategy\Models\StrategyTestRun;
use Carbon\CarbonImmutable;

/**
 * Why a rule's trades lose and why they win (phase 1 of the plan "From idea to paper", owner 1 Jan 2027: "generating the
 * Trade Report focused solely on the learning days. Record each trade's entry time, side, level type, and outcome to clarify
 * the reasons behind wins and losses"). Learning days only, always: the run's trades before today's exam days, even once an
 * exam was used (split-rule-1). Each trade's level and its best move your way come from the backtest (Sentinel
 * ir_eval level, bench.priced mfe_r); a run made before they were recorded has neither and says so. Read only, in R.
 * The same splits as Sentinel's strategies/trade_report.py.
 */
final class TradeReport
{
    public const MIN_ROW = 5;

    /** The splits known when the trade starts: only these can name a reason ("loses most"); how it ended is the result itself. */
    public const BEFORE = ['Entry hour (IST)', 'Side', 'Level or zone', "Last session's move", 'Reaction candle size', 'Trend (1-hour EMA)', "Day's volatility", 'Weekday'];

    private const SESSIONS = ['asia' => 'Asia', 'london' => 'London', 'newyork' => 'New York', 'nse_day' => 'NSE day', 'mcx_session' => 'MCX session'];  // a split row with fewer trades is shown but never called a reason

    /** @return ?array{trades: int, net_r: float, won: ?int, hidden: int, recorded: bool, splits: array<string, list<array>>, list: list<array>, worst: ?array, best: ?array} */
    public static function of(StrategyTestRun $run): ?array
    {
        $all = array_values(array_filter(TestRunTrades::storedAll($run), fn ($t) => isset($t['r'], $t['entry_ms'])));  // every day, then the exam days taken out here
        $file = storage_path('bot-sentinel/strategy-test-runs/run-'.$run->id.'-extras.json');  // an older run's levels, worked out later (trade_extras.py)
        $extra = is_file($file) ? (json_decode((string) file_get_contents($file), true)['trades'] ?? []) : [];
        if ($extra !== []) {
            $all = array_map(fn ($t) => $t + array_filter($extra[(string) ($t['conf_ms'] ?? '')] ?? [], fn ($v) => $v !== null), $all);
        }
        $seen = ExamWindow::mask($all);
        if ($seen === []) {
            return null;
        }
        $at = fn ($t) => CarbonImmutable::createFromTimestampMs((int) $t['entry_ms'])->timezone('Asia/Kolkata');
        $mins = fn ($t) => isset($t['exit_ms']) ? (int) round(((int) $t['exit_ms'] - (int) $t['entry_ms']) / 60_000) : null;
        $recorded = count(array_filter($seen, fn ($t) => isset($t['mfe_r']))) > 0;
        $ctx = count(array_filter($seen, fn ($t) => isset($t['ctx_session_move']) || isset($t['ctx_trend']))) > 0;  // trade-context-1
        $splits = [
            'Entry hour (IST)' => self::rows($seen, fn ($t) => $at($t)->format('H').':xx'),
            'Side' => self::rows($seen, fn ($t) => ucfirst((string) ($t['side'] ?? '?'))),
            'Level or zone' => $recorded ? self::rows($seen, fn ($t) => self::level($t['level'] ?? null)) : [],
            'How it ended' => self::rows($seen, fn ($t) => self::ending($t['exit_kind'] ?? null)),
            "Last session's move" => $ctx ? self::rows($seen, fn ($t) => isset($t['ctx_session_move'])
                ? ucfirst($t['ctx_session_move']).($t['ctx_session_move'] === 'flat' ? ' ' : ' the ').(self::SESSIONS[$t['ctx_session'] ?? ''] ?? ($t['ctx_session'] ?? '')).' move' : 'not known') : [],
            'Reaction candle size' => $ctx ? self::rows($seen, fn ($t) => self::candle($t['ctx_candle_atr'] ?? null)) : [],
            'Trend (1-hour EMA)' => $ctx ? self::rows($seen, fn ($t) => isset($t['ctx_trend']) ? ($t['ctx_trend'] === 'with' ? 'With the trend' : 'Against the trend') : 'not known') : [],
            "Day's volatility" => $ctx ? self::rows($seen, fn ($t) => isset($t['ctx_vol']) ? ucfirst($t['ctx_vol']).' day' : 'not known') : [],
            'Best move your way before it ended' => $recorded ? self::rows($seen, fn ($t) => self::reach($t['mfe_r'] ?? null)) : [],
            'Time in the trade' => self::rows($seen, fn ($t) => ($m = $mins($t)) === null ? '?' : ($m < 10 ? 'under 10 min' : ($m <= 30 ? '10–30 min' : ($m <= 60 ? '30–60 min' : 'over 60 min')))),
            'Weekday' => self::rows($seen, fn ($t) => $at($t)->format('D')),
        ];
        $rows = [];
        foreach (array_intersect_key($splits, array_flip(self::BEFORE)) as $name => $list) {  // a reason is known before the trade, not its outcome
            foreach ($list as $r) {
                if ($r['n'] >= self::MIN_ROW) {
                    $rows[] = ['split' => $name] + $r;
                }
            }
        }
        usort($rows, fn ($a, $b) => $a['r'] <=> $b['r']);
        $rs = array_map(fn ($t) => (float) $t['r'], $seen);

        return ['trades' => count($seen), 'net_r' => round(array_sum($rs), 2), 'won' => (int) round(100 * count(array_filter($rs, fn ($r) => $r > 0)) / count($rs)),
            'hidden' => count($all) - count($seen), 'recorded' => $recorded, 'context' => $ctx, 'splits' => array_filter($splits),
            'worst' => ($rows[0]['r'] ?? 0) < 0 ? $rows[0] : null, 'best' => ($r = end($rows)) && $r['r'] > 0 ? $r : null,
            'list' => array_map(fn ($t) => ['when' => $at($t)->format('j M Y, H:i'), 'side' => ucfirst((string) ($t['side'] ?? '')), 'level' => $recorded ? self::level($t['level'] ?? null) : null,
                'ended' => self::ending($t['exit_kind'] ?? null), 'r' => round((float) $t['r'], 2), 'mfe' => isset($t['mfe_r']) ? (float) $t['mfe_r'] : null, 'mins' => $mins($t),
                'around' => $ctx ? implode(' · ', array_filter([
                    isset($t['ctx_session_move']) ? $t['ctx_session_move'].' '.(self::SESSIONS[$t['ctx_session'] ?? ''] ?? '') : null,
                    isset($t['ctx_candle_atr']) ? number_format((float) $t['ctx_candle_atr'], 1).' ATR candle' : null,
                    isset($t['ctx_trend']) ? $t['ctx_trend'].' trend' : null,
                    isset($t['ctx_vol']) ? $t['ctx_vol'] : null])) : null], $seen)];
    }

    /** @return list<array{key: string, n: int, r: float, won: int}> */
    private static function rows(array $trades, callable $key): array
    {
        $g = [];
        foreach ($trades as $t) {
            $g[(string) $key($t)][] = (float) $t['r'];
        }
        ksort($g, SORT_NATURAL);

        return array_map(fn ($k, $v) => ['key' => (string) $k, 'n' => count($v), 'r' => round(array_sum($v), 2),
            'won' => (int) round(100 * count(array_filter($v, fn ($r) => $r > 0)) / count($v))], array_keys($g), $g);
    }

    /** A level's kind, without its price or date: the report groups trades by the kind of level they started at. */
    public static function level(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return 'not named';
        }
        $n = preg_replace('/\(.*?\)/u', '', $name);  // "(5m)"
        $n = preg_replace('/\d[\d.,:]*\s*[–-]\s*\d[\d.,:]*/u', '', (string) $n);  // a zone's prices, a session's clock times
        $n = preg_replace('/\s*\b\d[\d.,:]*\b(\s*(pts|points))?/u', '', (string) $n);  // a price
        $n = preg_replace("/\s+'s\b/u", '', (string) $n);  // "New York 08:30–15:30's low" -> "New York low"
        $n = trim((string) preg_replace('/\s+/u', ' ', (string) $n));

        return $n === '' ? $name : ucfirst($n);
    }

    public static function ending(?string $kind): string
    {
        return ['target' => 'Target hit', 'stop' => 'Stopped', 'open_min' => 'Time limit', 'time' => 'Session end', 'session' => 'Session end',
            'signal' => 'Exit signal', 'breakeven' => 'Stopped at entry'][$kind ?? ''] ?? ($kind ? ucfirst(str_replace('_', ' ', $kind)) : 'Other');
    }

    /** The reaction candle in ATR, by the bands of config/trade_context.json (candle.bands). */
    private static function candle(mixed $x): string
    {
        if ($x === null) {
            return 'not known';
        }
        static $b = null;
        $b ??= (json_decode((string) file_get_contents(base_path('config/trade_context.json')), true)['candle']['bands'] ?? [0.8, 1.5]);
        $x = (float) $x;

        return $x < $b[0] ? 'Small, under '.$b[0].' ATR' : ($x <= $b[1] ? $b[0].'–'.$b[1].' ATR' : 'Big, over '.$b[1].' ATR');
    }

    private static function reach(?float $r): string
    {
        return $r === null ? '?' : ($r < 0.5 ? 'under +0.5R' : ($r < 1 ? '+0.5R to +1R' : ($r < 2 ? '+1R to +2R' : '+2R or more')));
    }
}
