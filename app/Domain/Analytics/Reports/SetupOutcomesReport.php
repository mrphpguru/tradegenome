<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SetupOutcomeRow;
use App\Domain\Analytics\DTOs\SetupOutcomesResult;
use App\Domain\Analytics\Metrics\AverageR;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Enums\FundingWallet;
use App\Domain\Execution\Enums\SentinelSetup;
use App\Domain\Execution\Models\StrategyExecution;
use InvalidArgumentException;

/**
 * Real closed trades split by the setup the trader tagged, the CoinDCX wallet, both, or the symbol
 * (66_TRADE_SETUP_TAG.md). Cohort splits only, every group with its sample size; descriptive numbers only.
 * Untagged trades form their own group and are never assigned to a setup.
 */
final class SetupOutcomesReport
{
    public const DIMENSIONS = ['setup', 'wallet', 'setup_wallet', 'symbol'];

    public const MIN_SAMPLE = 5;

    public const UNTAGGED = 'untagged';

    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
        private readonly WinRate $winRate,
        private readonly AverageR $averageR,
        private readonly Expectancy $expectancy,
    ) {
    }

    /**
     * `$source` keeps only trades imported from that broker feed (e.g. coindcx_futures): one currency per answer, never
     * a sum across brokers.
     */
    public function build(Period $period, Scope $scope, string $by = 'setup', ?string $setup = null, ?string $wallet = null,
        ?string $source = null): SetupOutcomesResult
    {
        if (! in_array($by, self::DIMENSIONS, true)) {
            throw new InvalidArgumentException("Unknown dimension '{$by}': one of ".implode(', ', self::DIMENSIONS).'.');
        }
        $all = $this->query->run($period, $scope)
            ->when($source !== null, fn ($c) => $c->filter(fn (StrategyExecution $e) => $e->imported_from === $source))
            ->when($setup !== null, fn ($c) => $c->filter(fn (StrategyExecution $e) => ($e->sentinel_setup ?? self::UNTAGGED) === $setup))
            ->when($wallet !== null, fn ($c) => $c->filter(fn (StrategyExecution $e) => $e->funding_wallet === $wallet))
            ->values();
        $rows = [];
        foreach ($all->groupBy(fn (StrategyExecution $e) => $this->key($e, $by)) as $key => $trades) {
            $pnl = '0';
            $wins = $losses = 0;
            foreach ($trades as $e) {
                $p = (string) ($e->realized_pnl ?? '0');
                $pnl = bcadd($pnl, $p, 8);
                $cmp = bccomp($p, '0', 8);
                $wins += $cmp > 0 ? 1 : 0;
                $losses += $cmp < 0 ? 1 : 0;
            }
            $rows[] = new SetupOutcomeRow(
                key: (string) $key, label: $this->label((string) $key, $by), trades: $trades->count(), wins: $wins,
                losses: $losses, winRate: $this->winRate->calculate($trades), averageR: $this->averageR->calculate($trades),
                expectancy: $this->expectancy->calculate($trades), totalPnl: bcadd($pnl, '0', 4),
                enoughData: $trades->count() >= self::MIN_SAMPLE,
            );
        }
        usort($rows, fn (SetupOutcomeRow $a, SetupOutcomeRow $b) => [$b->trades, $a->key] <=> [$a->trades, $b->key]);

        return new SetupOutcomesResult($period, $scope, $by, $rows, self::MIN_SAMPLE, $all->count(),
            $all->filter(fn (StrategyExecution $e) => $e->sentinel_setup === null)->count());
    }

    private function key(StrategyExecution $e, string $by): string
    {
        $setup = $e->sentinel_setup ?? self::UNTAGGED;
        $wallet = $e->funding_wallet ?? 'unknown';

        return match ($by) {
            'setup' => $setup,
            'wallet' => $wallet,
            'setup_wallet' => $setup.'|'.$wallet,
            'symbol' => (string) $e->symbol,
        };
    }

    private function label(string $key, string $by): string
    {
        $setup = fn (string $s) => $s === self::UNTAGGED ? 'Not tagged' : (SentinelSetup::tryFrom($s)?->label() ?? $s);
        $wallet = fn (string $w) => FundingWallet::tryFrom($w)?->label() ?? 'Wallet not recorded';
        if ($by === 'setup_wallet') {
            [$s, $w] = explode('|', $key, 2);

            return $setup($s).' · '.$wallet($w);
        }

        return match ($by) {
            'setup' => $setup($key),
            'wallet' => $wallet($key),
            'symbol' => $key,
        };
    }
}
