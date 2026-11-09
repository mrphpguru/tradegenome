<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\FundingWallet;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\SentinelSetup;
use InvalidArgumentException;

/**
 * One broker trade, flat to flat, as the broker recorded it (36_COINDCX_ACCOUNT_SYNC.md P2): the first fill is the
 * entry; then scale-ins, partial exits and, when the position is flat again, the exit. `key` is the trade's dedup_key
 * (the broker and its first order), so syncing the same trade again finds it.
 */
final class BrokerTradeData
{
    /** @param list<BrokerFillData> $fills in time order */
    public function __construct(
        public readonly string $key,
        public readonly int $strategyVersionId,
        public readonly string $symbol,
        public readonly Direction $direction,
        public readonly array $fills,
        public readonly ?string $stop = null,
        public readonly ?string $target = null,
        public readonly ?FundingWallet $wallet = null,
        public readonly ?SentinelSetup $setup = null,
        public readonly ?string $setupKey = null,
    ) {
        if ($fills === [] || $fills[0]->kind !== LegKind::Entry) {
            throw new InvalidArgumentException('A broker trade starts with its entry fill.');
        }
        foreach ($fills as $i => $f) {
            if ($i > 0 && $f->kind === LegKind::Entry) {
                throw new InvalidArgumentException('Only the first fill is the entry.');
            }
            if ($i > 0 && $f->executedAt->lt($fills[$i - 1]->executedAt)) {
                throw new InvalidArgumentException('The fills are not in time order.');
            }
        }
    }
}
