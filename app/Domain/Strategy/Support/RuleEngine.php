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

    /** An official run that still counts: waiting, running, or done by today's engine. */
    public static function counts(StrategyTestRun $run): bool
    {
        return $run->status !== TestRunStatus::Failed && ! self::outdated($run);
    }
}
