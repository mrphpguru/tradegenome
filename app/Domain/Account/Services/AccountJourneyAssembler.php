<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\AccountJourney;
use App\Domain\Account\DTOs\AccountStatement;
use App\Domain\Account\DTOs\JourneyMonth;
use App\Domain\Account\DTOs\JourneySetup;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Services\BrokerTradeSyncService;
use Carbon\CarbonImmutable;

/**
 * The trades behind an account's money (ACC-1 §6): the journal's closed CoinDCX trades in that wallet, per month and
 * per setup, read only through AnalyticsService (the analytics invariant). Counts and R only — the journal keeps P&L in
 * the instrument's currency (USDT), the account in its own, so money stays on the account side and is never converted.
 */
final class AccountJourneyAssembler
{
    public function __construct(private readonly AnalyticsService $analytics) {}

    public function forStatement(int $userId, AccountStatement $st, string $broker, string $tz, ?CarbonImmutable $now = null): ?AccountJourney
    {
        if ($broker !== 'coindcx' || $st->since === null) {
            return null;
        }
        $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        $scope = new Scope($userId);
        $source = BrokerTradeSyncService::SOURCE_COINDCX;
        $months = [];
        foreach ($st->months as $m) {
            $start = CarbonImmutable::parse($m->month.'-01', $tz)->startOfDay();
            $r = $this->analytics->setupOutcomes(new Period($start, $start->addMonthNoOverflow(), PeriodGranularity::Month, $m->label),
                $scope, 'setup', null, $st->currency, $source);
            $months[$m->month] = new JourneyMonth($m->month, $r->totalTrades,
                array_sum(array_map(fn ($row) => $row->wins, $r->rows)), array_sum(array_map(fn ($row) => $row->losses, $r->rows)));
        }
        $start = $st->since->startOfMonth();
        $all = $this->analytics->setupOutcomes(new Period($start, $now->addDay()->startOfDay(), PeriodGranularity::Custom,
            $start->toDateString().' to '.$now->toDateString()), $scope, 'setup', null, $st->currency, $source);
        $setups = array_map(fn ($row) => new JourneySetup($row->label, $row->trades, $row->wins, $row->losses,
            $row->winRate->hasSamples() ? bcmul($row->winRate->value, '100', 1) : null,  // WinRate is a 0–1 ratio
            $row->averageR->hasSamples() ? bcadd($row->averageR->value, '0', 2) : null, $row->enoughData), $all->rows);

        return new AccountJourney($months, $setups, $all->totalTrades, $all->untagged, $all->minSample);
    }
}
