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
        $out = [];
        foreach ($result['short_history'] ?? [] as $s) {
            $n = (int) $s['period'];
            $days = (int) $s['days'];
            $out[] = 'EMA '.$n.' on '.($words[$s['tf']] ?? $s['tf']).' candles is used once it has seen '.number_format($warm * $n).' candles. '
                .'On '.$days.' '.($days === 1 ? 'day' : 'days').' of this test our data did not go back that far, so no trade could start then'
                .'.';
        }

        return $out;
    }

    /** An official run that still counts: waiting, running, or done by today's engine. */
    public static function counts(StrategyTestRun $run): bool
    {
        return $run->status !== TestRunStatus::Failed && ! self::outdated($run);
    }
}
