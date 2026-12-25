<?php

namespace App\Domain\Strategy\Support;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;

/**
 * The rule engine's version (config/strategy_stages.json › rule_engine, the same number Sentinel's ir_eval stamps on
 * every test result). Raised when a fix changes what the engine finds: an official test made by an older engine may run
 * once more on the new one, because the rule is the same and the engine was wrong (23 Dec 2026, run 19: 0 trades before
 * the EMA-start fix). A result without a stamp is engine 1.
 */
final class RuleEngine
{
    public static function version(): int
    {
        return (int) json_decode((string) file_get_contents(base_path('config/strategy_stages.json')), true, 512, JSON_THROW_ON_ERROR)['rule_engine']['version'];
    }

    /** How a trade's Story is drawn (config/strategy_stages.json › trade_story): stories kept from an older one are made again. */
    public static function storyVersion(): int
    {
        return (int) json_decode((string) file_get_contents(base_path('config/strategy_stages.json')), true, 512, JSON_THROW_ON_ERROR)['trade_story']['version'];
    }

    public static function of(StrategyTestRun $run): int
    {
        return (int) ($run->result['engine'] ?? 1);
    }

    /** A finished official test that an older engine made: it can be run again. */
    public static function outdated(?StrategyTestRun $run): bool
    {
        return $run !== null && $run->status === TestRunStatus::Done && self::of($run) < self::version();
    }

    /**
     * The test's EMAs that had too little history on some days (Sentinel result short_history, Mark Library ema; owner 23
     * Dec 2026: say it in plain words instead of finding 0 trades). One sentence each.
     *
     * @return list<string>
     */
    public static function shortHistory(array $result): array
    {
        $words = app(\App\Domain\StrategyCompiler\Blocks\Vocabulary::class)->all()['timeframe_words'] ?? [];
        $warm = (int) (\App\Domain\StrategyCompiler\Blocks\MarkCatalog::entry('ema')['settings']['warmup_periods'] ?? 5);
        $day = fn (string $d) => \Carbon\CarbonImmutable::parse($d)->format('j M Y');
        $out = [];
        foreach ($result['short_history'] ?? [] as $s) {
            $n = (int) $s['period'];
            $days = (int) $s['days'];
            $short = ['ema' => 'EMA', 'rsi' => 'RSI', 'macd' => 'MACD', 'supertrend' => 'Supertrend', 'adx' => 'ADX', 'bands' => 'Bollinger bands', 'sma' => 'SMA'];
            $ema = ($short[$s['mark'] ?? 'ema'] ?? (string) (\App\Domain\StrategyCompiler\Blocks\MarkCatalog::entry((string) $s['mark'])['name'] ?? $s['mark'])).match ($s['mark'] ?? '') { 'trendline' => 's', 'market_structure', 'sr_zone', 'equal_hl', 'channel', 'order_block', 'supply_demand', 'fib' => '', default => ' '.$n }.' on '.($words[$s['tf']] ?? $s['tf']).' candles';
            $warm = (int) (\App\Domain\StrategyCompiler\Blocks\MarkCatalog::entry((string) ($s['mark'] ?? 'ema'))['settings']['warmup_periods'] ?? 5);
            $count = $days.' '.($days === 1 ? 'day' : 'days');
            if (($s['from_start'] ?? false) && isset($s['first'], $s['last'])) {  // only the warm-up at the start of the market's data
                $out[] = ['calm' => true, 'text' => 'Our data for this market starts on '.$day($s['first']).'. The first '.$count.' warmed up '.$ema
                    .' ('.number_format($warm * $n).' candles), so trades could start from '.$day(\Carbon\CarbonImmutable::parse($s['last'])->addDay()->toDateString())
                    .'. The rest of the test ran in full.'];

                continue;
            }
            $out[] = ['calm' => false, 'text' => $ema.' is used once it has seen '.number_format($warm * $n).' candles. '
                .'On '.$count.' of this test'.(isset($s['first'], $s['last']) ? ' (between '.$day($s['first']).' and '.$day($s['last']).')' : '')
                .' our data did not go back that far, so no trade could start then.'];
        }

        return $out;
    }

    /**
     * Why a finished test has no trades, in one sentence naming the step that never came true (owner 23 Dec 2026), from
     * Sentinel's funnel (ir_eval.funnel: days, starts, passed, trades, lines "box.line" => starts it was true at). Null
     * when there are trades or the test predates the funnel.
     */
    public static function noTrades(array $result, array $ir): ?string
    {
        $f = $result['funnel'] ?? null;
        if (! is_array($f) || (int) ($result['trades'] ?? 0) > 0 || (int) ($f['trades'] ?? 0) > 0) {
            return null;
        }
        $r = app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class);
        $days = (int) ($f['days'] ?? 0);
        $starts = (int) ($f['starts'] ?? 0);
        if ($starts === 0) {
            return 'No trades: the start never happened on the '.number_format($days).' days tested.';
        }
        $times = number_format($starts).' '.($starts === 1 ? 'time' : 'times');
        if ((int) ($f['passed'] ?? 0) === 0) {
            foreach ($f['lines'] ?? [] as $k => $n) {
                [$w, $l] = array_map('intval', explode('.', (string) $k));
                $line = $ir['ways'][$w]['all'][$l] ?? null;
                if ((int) $n === 0 && $line !== null) {
                    return 'No trades: the start happened '.$times.', but “'.$r->words($line, $ir, true).'” was never true at a start.';
                }
            }

            return 'No trades: the start happened '.$times.', but the Which way lines were never all true at the same start.';
        }

        return 'No trades: '.number_format((int) $f['passed']).' starts passed every check, but no order was filled.';
    }

    /** An official run that still counts: waiting, running, or done by today's engine. */
    public static function counts(StrategyTestRun $run): bool
    {
        return $run->status !== TestRunStatus::Failed && ! self::outdated($run);
    }
}
