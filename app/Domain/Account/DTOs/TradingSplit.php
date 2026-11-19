<?php

namespace App\Domain\Account\DTOs;

/** What trading did, as the broker broke it down. All signed, in the account's currency: pnl + fees + funding + unsplit = trading. */
final readonly class TradingSplit
{
    public function __construct(
        public string $pnl,         // realized P&L of the fills
        public string $fees,        // negative: fees charged
        public string $funding,     // funding paid (−) or received (+)
        public string $unsplit,     // trading entries the breakdown does not cover (normally 0)
        public int $fills,
        public int $liquidations,
    ) {}
}
