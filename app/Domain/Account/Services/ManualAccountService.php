<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\ManualEntryData;
use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Enums\TransactionSource;
use App\Domain\Account\Models\AccountTransaction;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Repositories\Contracts\AccountRepository;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Accounts and entries the trader keeps by hand (ACC-1 §6): money outside a broker, or trading elsewhere. A broker
 * account takes no hand-typed entries — its ledger is the broker's and is checked against the broker's balance — and a
 * broker entry is never deleted.
 */
final class ManualAccountService
{
    public const CURRENCIES = ['INR', 'USDT'];

    public function __construct(private readonly AccountRepository $accounts) {}

    public function openAccount(int $userId, string $name, string $currency): TradingAccount
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new InvalidArgumentException('Give the account a name (up to 64 characters).');
        }
        if (! in_array($currency, self::CURRENCIES, true)) {
            throw new InvalidArgumentException('Currency is INR or USDT.');
        }
        foreach ($this->accounts->accountsForUser($userId) as $a) {
            if ($a->broker === 'manual' && $a->currency === $currency && Str::slug($a->name) === Str::slug($name)) {
                throw new InvalidArgumentException('You already have an account with that name.');
            }
        }

        return $this->accounts->createManualAccount($userId, $name, $currency);
    }

    public function addEntry(ManualEntryData $d): AccountTransaction
    {
        $account = $this->accounts->findAccountForUser($d->userId, $d->accountId);
        if ($account === null) {
            throw new InvalidArgumentException('Unknown account.');
        }
        if ($account->broker !== 'manual') {
            throw new InvalidArgumentException('This account is filled by the broker; entries are added to accounts you keep by hand.');
        }
        if (! is_numeric($d->amount) || bccomp($d->amount, '0', 12) === 0) {
            throw new InvalidArgumentException('Enter an amount other than zero.');
        }
        $amount = bcadd($d->amount, '0', 12);
        $abs = ltrim($amount, '-');
        $signed = match ($d->kind) {
            TransactionKind::Deposit => $abs,
            TransactionKind::Withdrawal => '-'.$abs,
            TransactionKind::Trading, TransactionKind::Other => $amount,
        };

        return $this->accounts->addTransaction($d->userId, $account->id, [
            'occurred_at' => $d->occurredAt->setTimezone('UTC'),
            'kind' => $d->kind->value,
            'amount' => $signed,
            'source' => TransactionSource::Manual->value,
            'dedup_key' => 'manual:'.Str::uuid()->toString(),
            'note' => $d->note !== null && trim($d->note) !== '' ? mb_substr(trim($d->note), 0, 500) : null,
        ]);
    }

    public function deleteEntry(int $userId, int $transactionId): void
    {
        $t = $this->accounts->findTransactionForUser($userId, $transactionId);
        if ($t === null) {
            throw new InvalidArgumentException('Unknown entry.');
        }
        if ($t->source !== TransactionSource::Manual) {
            throw new InvalidArgumentException('Entries read from the broker stay as the broker reported them.');
        }
        $this->accounts->deleteTransaction($t);
    }
}
