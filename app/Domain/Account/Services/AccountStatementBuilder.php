<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\AccountStatement;
use App\Domain\Account\DTOs\BalanceCheck;
use App\Domain\Account\DTOs\CapitalFlow;
use App\Domain\Account\DTOs\StatementMonth;
use App\Domain\Account\DTOs\StatementSummary;
use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Repositories\Contracts\AccountRepository;
use Carbon\CarbonImmutable;

/**
 * The account's journey, derived on read from its ledger (docs/ACC-1_ACCOUNT_LEDGER.md §4): what was brought in and
 * taken out, what trading did, the balance, month by month, and a check against the broker's own balance.
 * Read-only. bcmath at 12 places; percentages truncate to 2.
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
        $rows = $this->accounts->transactionsForAccount($userId, $accountId);

        $in = $out = $trading = $other = '0';
        $entries = 0;
        $months = [];
        $flows = [];
        foreach ($rows as $r) {
            $at = $r->occurred_at->setTimezone($tz);
            $m = &$months[$at->format('Y-m')];
            $m ??= ['in' => '0', 'out' => '0', 'result' => '0', 'entries' => 0];
            $amount = (string) $r->amount;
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
                    $m['result'] = bcadd($m['result'], $amount, self::SCALE);
                    $m['entries']++;
                    $entries++;
                    break;
                case TransactionKind::Other:
                    $other = bcadd($other, $amount, self::SCALE);
                    $m['result'] = bcadd($m['result'], $amount, self::SCALE);
                    break;
            }
            unset($m);
            if ($r->kind->isCapitalFlow()) {
                $flows[] = new CapitalFlow($at, $r->kind, $amount);
            }
        }
        $result = bcadd($trading, $other, self::SCALE);
        $balance = bcadd(bcsub($in, $out, self::SCALE), $result, self::SCALE);
        $since = $rows->isEmpty() ? null : $rows->first()->occurred_at->setTimezone($tz);

        return new AccountStatement(
            accountId: $account->id,
            name: $account->name,
            currency: $account->currency,
            since: $since,
            summary: new StatementSummary($in, $out, $trading, $other, $result, $balance, $this->pct($result, $in), $entries),
            check: $this->check($userId, $accountId, $balance, $tz),
            months: $since === null ? [] : $this->months($months, $since, $now),
            flows: $flows,
        );
    }

    /** @param array<string, array{in: string, out: string, result: string, entries: int}> $byMonth */
    private function months(array $byMonth, CarbonImmutable $since, CarbonImmutable $now): array
    {
        $out = [];
        $opening = '0';
        for ($d = $since->startOfMonth(); $d->lessThanOrEqualTo($now); $d = $d->addMonthNoOverflow()) {
            $m = $byMonth[$d->format('Y-m')] ?? ['in' => '0', 'out' => '0', 'result' => '0', 'entries' => 0];
            $closing = bcadd(bcsub(bcadd($opening, $m['in'], self::SCALE), $m['out'], self::SCALE), $m['result'], self::SCALE);
            $out[] = new StatementMonth($d->format('Y-m'), $d->format('M Y'), $opening, $m['in'], $m['out'], $m['result'],
                $closing, $this->pct($m['result'], bcadd($opening, $m['in'], self::SCALE)), $m['entries']);
            $opening = $closing;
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
        $abs = bccomp($diff, '0', self::SCALE) < 0 ? bcsub('0', $diff, self::SCALE) : $diff;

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
