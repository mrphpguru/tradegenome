<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\TestRunWake;
use App\Models\User;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The owner's "Test now" (mockup 115): queues one bench run of a stored rule version for Sentinel on the T40.
 * "all" is the official test (whole window, sealed last 2 months, verdict) and runs once per version and market, so
 * the sealed months stay a one-shot test. Shorter periods are explore runs: Sentinel ends them where the sealed
 * months begin and they never give a verdict. The window and the sealed rule are worked out by the bench (doc 113).
 */
final class QueueTestRun
{
    /** Markets the bench has data for (CoinDCX 1-minute candles, doc 113) => [name, default second market]. */
    public const MARKETS = [
        'xau' => ['Gold', 'xag'],
        'xag' => ['Silver', 'xau'],
        'cl' => ['Crude oil', 'ng'],
        'ng' => ['Natural gas', 'cl'],
        // owner 23 Dec 2026 ("same rule on another market"): CoinDCX 1-minute history held from 2021 (BTC) / 2022 (ETH)
        'btc' => ['Bitcoin', 'eth'],
        'eth' => ['Ether', 'btc'],
        // owner 15 Dec 2026: NIFTY on our own data, private (never on the public lab until he decides at launch)
        'nifty' => ['NIFTY 50 (private)', null],
        // owner 22 Dec 2026: MCX on our own data (the main contract's front-month future + its option chain), private
        'mcx_crude' => ['MCX Crude oil (private)', null],
        'mcx_natgas' => ['MCX Natural gas (private)', null],
        'mcx_gold' => ['MCX Gold (private)', null],
        'mcx_silver' => ['MCX Silver (private)', null],
    ];

    public const PERIODS = [
        'all' => 'All our data (official verdict)',
        '3m' => '3 months before the sealed part (explore)',
        '6m' => '6 months before the sealed part (explore)',
        'custom' => 'Custom dates (explore)',
    ];

    /**
     * The switch that paused MCX tests on 22 Dec (run 15 grew to 6.6 GB). Open again since the chain reader keeps only a
     * few days in memory and every test process is capped (Sentinel publiclab/testruns: 2,500 MB, 30 minutes).
     */
    public static function mcxTestsOpen(): bool
    {
        return true;
    }

    public function __invoke(StrategyVersion $version, string $market, string $period, ?User $by = null,
        ?string $from = null, ?string $to = null, bool $withSecond = true): StrategyTestRun
    {
        if (! is_array($version->ir) || ! $version->ir_hash) {
            throw new InvalidArgumentException('This version has no rule blocks to test.');
        }
        if (! isset(self::MARKETS[$market])) {
            throw new InvalidArgumentException('We have no test data for that market yet.');
        }
        if (str_starts_with($market, 'mcx_') && ! self::mcxTestsOpen()) {
            throw new InvalidArgumentException('MCX backtests are paused for a short fix: one test used too much memory on the T40. Your rule is saved; test it once this note is gone.');
        }
        if (! isset(self::PERIODS[$period])) {
            throw new InvalidArgumentException('Pick a test period.');
        }
        $official = $period === 'all';
        if ($official && StrategyTestRun::where('strategy_version_id', $version->id)->where('market', $market)
            ->where('kind', StrategyTestRun::OFFICIAL)->where('status', '!=', TestRunStatus::Failed->value)->get()
            ->contains(fn ($r) => \App\Domain\Strategy\Support\RuleEngine::counts($r))) {  // an older engine's test may run once more
            throw new InvalidArgumentException('The official test of this version on '.self::MARKETS[$market][0]
                .' has already run. It runs once, so the sealed months stay unseen; change the rule as a new version to test again.');
        }
        if (StrategyTestRun::where('strategy_version_id', $version->id)
            ->whereIn('status', [TestRunStatus::Queued->value, TestRunStatus::Running->value])->count() >= 3) {
            throw new InvalidArgumentException('Three tests of this version are already waiting. Let them finish first.');
        }
        [$fromDate, $toDate] = [null, null];
        if ($period === 'custom') {
            try {
                $fromDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $from);
                $toDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $to);
            } catch (\Throwable) {
                throw new InvalidArgumentException('Give both dates for a custom test.');
            }
            if (! $fromDate || ! $toDate || $fromDate->gte($toDate)) {
                throw new InvalidArgumentException('The start date must be before the end date.');
            }
        }

        $run = StrategyTestRun::create([
            'strategy_version_id' => $version->id,
            'market' => $market,
            'second_market' => $official && $withSecond ? self::MARKETS[$market][1] : null,  // "same rule on…" rows are their own runs
            'period' => $period,
            'kind' => $official ? StrategyTestRun::OFFICIAL : StrategyTestRun::EXPLORE,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'status' => TestRunStatus::Queued,
            'requested_by' => $by?->id,
        ]);
        TestRunWake::ring();

        return $run;
    }
}
