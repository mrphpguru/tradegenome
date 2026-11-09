<?php

namespace App\Domain\Execution\Enums;

/** The CoinDCX futures wallet that holds a position (65_TWO_WALLETS.md). Any strategy can use either wallet. */
enum FundingWallet: string
{
    case Inr = 'INR';
    case Usdt = 'USDT';

    public function label(): string
    {
        return match ($this) {
            self::Inr => '₹ INR',
            self::Usdt => '$ USDT',
        };
    }
}
