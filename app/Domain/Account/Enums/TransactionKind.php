<?php

namespace App\Domain\Account\Enums;

/** What a money movement of a trading account is (docs/ACC-1_ACCOUNT_LEDGER.md §2). */
enum TransactionKind: string
{
    case Deposit = 'deposit';         // money the trader brought into the account
    case Withdrawal = 'withdrawal';   // money the trader took out
    case Trading = 'trading';         // a trade's result as the broker booked it (P&L, fees, funding together)
    case Other = 'other';             // a broker entry with a reason not mapped yet; counted in the balance, shown apart

    public function label(): string
    {
        return match ($this) {
            self::Deposit => 'Brought in',
            self::Withdrawal => 'Taken out',
            self::Trading => 'Trading',
            self::Other => 'Other',
        };
    }

    /** Money the trader moved, as opposed to what trading did with it. */
    public function isCapitalFlow(): bool
    {
        return $this === self::Deposit || $this === self::Withdrawal;
    }
}
