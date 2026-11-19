<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\AccountStatement;
use App\Domain\Account\DTOs\BalanceCheck;
use App\Domain\Account\DTOs\CapitalFlow;
use App\Domain\Account\DTOs\CurvePoint;
use App\Domain\Account\DTOs\MarketSplit;
use App\Domain\Account\DTOs\StatementMonth;
use App\Domain\Account\DTOs\StatementSummary;
use App\Domain\Account\DTOs\TradingSplit;
use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Enums\TransactionSource;
use App\Domain\Account\Models\AccountTradeEntry;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Repositories\Contracts\AccountRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The account's journey, derived on read from its ledger (docs/ACC-1_ACCOUNT_LEDGER.md §4, §6): what was brought in
 * and taken out, what trading did (split into P&L, fees and funding where the broker breaks it down), the balance day
 * by day and month by month, and a check against the broker's own balance. Read-only. bcmath at 12 places;
 * percentages truncate to 2.
 */
final class AccountStatementBuilder
{
    private const SCALE = 12;

    /** Below this the ledger and the broker are the same balance (a paisa / a cent). */
    private const MATCH_WITHIN = '0.01';

    public function __construct(private readonly AccountRepository $accounts) {}

    /** @return list<TradingAccount> */
    public function accounts(int $userId): array
    {
        return $this->accounts->accountsForUser($userId)->all();
    }

    public function forAccount(int $userId, int $accountId, string $tz, ?CarbonImmutable $now = null): ?AccountStatement
    {
        $account = $this->accounts->findAccountForUser($userId, $accountId);
        if ($account === null) {
            return null;
        }
        $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        $manual = $account->broker === 'manual';
        $rows = $this->accounts->transactionsForAccount($userId, $accountId);
        $trades = $manual ? collect() : $this->accounts->tradeEntriesForAccount($userId, $accountId);

        $in = $out = $trading = $other = '0';
        $entries = 0;
        $months = [];
        $days = [];
        $flowDays = [];
        $flows = [];
        foreach ($rows as $r) {
            $at = $r->occurred_at->setTimezone($tz);
            $amount = (string) $r->amount;
            $m = $months[$at->format('Y-m')] ?? ['in' => '0', 'out' => '0', 'trading' => '0', 'result' => '0', 'entries' => 0];
            switch ($r->kind) {
                case TransactionKind::Deposit:
                    $in = bcadd($in, $amount, self::SCALE);
                    $m['in'] = bcadd($m['in'], $amount, self::SCALE);
                    break;
                case TransactionKind::Withdrawal:
                    $out = bcsub($out, $amount, self::SCALE);
                    $m['out'] = bcsub($m['out'], $amount, self::SCALE);
                    break;
                case TransactionKind::Trading:
                    $trading = bcadd($trading, $amount, self::SCALE);
                    $m['trading'] = bcadd($m['trading'], $amount, self::SCALE);
                    $m['result'] = bcadd($m['result'], $amount, self::SCALE);
                    $m['entries']++;
                    $entries++;
                    break;
                case TransactionKind::Other:
                    $other = bcadd($other, $amount, self::SCALE);
                    $m['result'] = bcadd($m['result'], $amount, self::SCALE);
                    break;
            }
            $months[$at->format('Y-m')] = $m;
            $d = $at->toDateString();
            $days[$d] = bcadd($days[$d] ?? '0', $amount, self::SCALE);
            $flowDays[$d] = $r->kind->isCapitalFlow() ? bcadd($flowDays[$d] ?? '0', $amount, self::SCALE) : ($flowDays[$d] ?? '0');
            if ($r->kind->isCapitalFlow() || $r->source === TransactionSource::Manual) {
                $flows[] = new CapitalFlow($r->id, $at, $r->kind, $amount, $r->source, $r->note);
            }
        }
        $result = bcadd($trading, $other, self::SCALE);
        $balance = bcadd(bcsub($in, $out, self::SCALE), $result, self::SCALE);
        $since = $rows->isEmpty() ? null : $rows->first()->occurred_at->setTimezone($tz);

        $split = null;
        $markets = [];
        $monthSplits = [];
        if ($trades->isNotEmpty()) {
            $split = $this->split($trades, $trading);
            $markets = $this->markets($trades);
            foreach ($trades->groupBy(fn (AccountTradeEntry $e) => $e->occurred_at->setTimezone($tz)->format('Y-m')) as $ym => $group) {
                $monthSplits[$ym] = $this->split($group, $months[$ym]['trading'] ?? '0');
            }
        }

        return new AccountStatement(
            accountId: $account->id,
            name: $account->name,
            currency: $account->currency,
            since: $since,
            summary: new StatementSummary($in, $out, $trading, $other, $result, $balance, $this->pct($result, $in), $entries),
            check: $manual ? null : $this->check($userId, $accountId, $balance, $tz),
            months: $since === null ? [] : $this->months($months, $monthSplits, $since, $now),
            flows: $flows,
            manual: $manual,
            split: $split,
            markets: $markets,
            curve: $since === null ? [] : $this->curve($days, $flowDays, $since, $now),
        );
    }

    /** @param Collection<int, AccountTradeEntry> $entries */
    private function split(Collection $entries, string $trading): TradingSplit
    {
        $pnl = $fees = $funding = '0';
        $fills = $liq = 0;
        foreach ($entries as $e) {
            if ($e->stage === AccountTradeEntry::STAGE_FUNDING) {
                $funding = bcadd($funding, (string) $e->pnl, self::SCALE);
            } else {
                $pnl = bcadd($pnl, (string) $e->pnl, self::SCALE);
                $fills++;
            }
            $fees = bcsub($fees, (string) $e->fee, self::SCALE);
            $liq += $e->stage === AccountTradeEntry::STAGE_LIQUIDATE ? 1 : 0;
        }
        $covered = bcadd(bcadd($pnl, $fees, self::SCALE), $funding, self::SCALE);

        return new TradingSplit($pnl, $fees, $funding, bcsub($trading, $covered, self::SCALE), $fills, $liq);
    }

    /**
     * @param  Collection<int, AccountTradeEntry>  $entries
     * @return list<MarketSplit>
     */
    private function markets(Collection $entries): array
    {
        $out = [];
        foreach ($entries->groupBy(fn (AccountTradeEntry $e) => self::market($e->pair)) as $market => $group) {
            $s = $this->split($group, '0');
            $net = bcadd(bcadd($s->pnl, $s->fees, self::SCALE), $s->funding, self::SCALE);
            $out[] = new MarketSplit((string) $market, $s->pnl, $s->fees, $s->funding, $net, $s->fills, $s->liquidations);
        }
        usort($out, fn (MarketSplit $a, MarketSplit $b) => bccomp($a->net, $b->net, self::SCALE) ?: strcmp($a->market, $b->market));

        return $out;
    }

    /** B-XAU_USDT → XAU */
    public static function market(string $pair): string
    {
        return preg_replace(['/^B-/', '/_(USDT|INR)$/'], '', $pair) ?: $pair;
    }

    /**
     * @param  array<string, array{in: string, out: string, trading: string, result: string, entries: int}>  $byMonth
     * @param  array<string, TradingSplit>  $splits
     */
    private function months(array $byMonth, array $splits, CarbonImmutable $since, CarbonImmutable $now): array
    {
        $out = [];
        $opening = '0';
        for ($d = $since->startOfMonth(); $d->lessThanOrEqualTo($now); $d = $d->addMonthNoOverflow()) {
            $ym = $d->format('Y-m');
            $m = $byMonth[$ym] ?? ['in' => '0', 'out' => '0', 'trading' => '0', 'result' => '0', 'entries' => 0];
            $closing = bcadd(bcsub(bcadd($opening, $m['in'], self::SCALE), $m['out'], self::SCALE), $m['result'], self::SCALE);
            $out[] = new StatementMonth($ym, $d->format('M Y'), $opening, $m['in'], $m['out'], $m['result'], $closing,
                $this->pct($m['result'], bcadd($opening, $m['in'], self::SCALE)), $m['entries'], $splits[$ym] ?? null);
            $opening = $closing;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $days  Y-m-d => every entry's sum that day
     * @param  array<string, string>  $flowDays  Y-m-d => money in / out that day
     * @return list<CurvePoint>
     */
    private function curve(array $days, array $flowDays, CarbonImmutable $since, CarbonImmutable $now): array
    {
        $out = [];
        $balance = $net = '0';
        for ($d = $since->startOfDay(); $d->lessThanOrEqualTo($now); $d = $d->addDay()) {
            $k = $d->toDateString();
            $balance = bcadd($balance, $days[$k] ?? '0', self::SCALE);
            $net = bcadd($net, $flowDays[$k] ?? '0', self::SCALE);
            $out[] = new CurvePoint($k, $balance, $net);
        }

        return $out;
    }

    private function check(int $userId, int $accountId, string $ledger, string $tz): ?BalanceCheck
    {
        $snap = $this->accounts->latestSnapshot($userId, $accountId);
        if ($snap === null) {
            return null;
        }
        $broker = bcadd((string) $snap->balance, '0', self::SCALE);
        $diff = bcsub($broker, $ledger, self::SCALE);
        $abs = ltrim($diff, '-');

        return new BalanceCheck($broker, $ledger, $diff, bccomp($abs, self::MATCH_WITHIN, self::SCALE) < 0,
            $snap->read_at->setTimezone($tz));
    }

    private function pct(string $part, string $base): ?string
    {
        if (bccomp($base, '0', self::SCALE) <= 0) {
            return null;
        }

        return bcmul(bcdiv($part, $base, self::SCALE), '100', 2);
    }
}
