<?php

namespace App\Domain\Account\Brokers;

use App\Domain\Account\DTOs\BrokerTradeEntryData;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A CoinDCX futures position transaction (POST /exchange/v1/derivatives/futures/positions/transactions) → a trade entry.
 * `amount` is the fill's realized P&L (or the funding, stage funding), `fee_amount` the fee, both in the margin currency;
 * checked on the owner's account 19 Nov 2026: Σ(amount − fee_amount) = the wallet's by_futures_order entries, to the paisa.
 */
final class CoinDcxPositionEntryMapper
{
    /** @param array{fill_id: string, margin_currency_short_name: string, pair: string, stage: string, amount: mixed, fee_amount?: mixed, position_id?: ?string, created_at: int|string} $row */
    public function map(array $row): BrokerTradeEntryData
    {
        $fee = $this->num($row['fee_amount'] ?? '0');
        if (bccomp($fee, '0', 12) < 0) {
            throw new InvalidArgumentException('A CoinDCX fee is never negative.');
        }

        return new BrokerTradeEntryData(
            currency: strtoupper((string) $row['margin_currency_short_name']),
            occurredAt: CarbonImmutable::createFromTimestampMsUTC((int) $row['created_at']),
            pair: (string) $row['pair'],
            stage: (string) $row['stage'],
            pnl: $this->num($row['amount']),
            fee: $fee,
            positionId: isset($row['position_id']) ? (string) $row['position_id'] : null,
            brokerRef: (string) $row['fill_id'],
        );
    }

    private function num(mixed $v): string
    {
        $v = trim((string) $v);
        if (! is_numeric($v)) {
            throw new InvalidArgumentException("Not a number: {$v}");
        }
        if (stripos($v, 'e') !== false) {
            $v = sprintf('%.12F', (float) $v);
        }

        return bcadd($v, '0', 12);
    }
}
