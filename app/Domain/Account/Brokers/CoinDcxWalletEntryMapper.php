<?php

namespace App\Domain\Account\Brokers;

use App\Domain\Account\DTOs\BrokerTransactionData;
use App\Domain\Account\Enums\TransactionKind;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A CoinDCX futures wallet entry (GET /exchange/v1/derivatives/futures/wallets/transactions) → a ledger row.
 * Reasons seen on the account (5 Apr – 19 Nov 2026): by_universal_wallet = a transfer between the trader's CoinDCX
 * main wallet and the futures wallet (money in or out), by_futures_order = what an order did to the wallet (realized
 * P&L, fees, funding — CoinDCX does not split them). Any other reason is kept as Other with its label, never guessed.
 */
final class CoinDcxWalletEntryMapper
{
    public const BROKER = 'coindcx';

    public const PRODUCT = 'futures';

    /** @param array{currency: string, transaction_type: string, amount: string|int|float, reason: string, created_at: int|string} $row */
    public function map(array $row): BrokerTransactionData
    {
        $type = strtolower((string) $row['transaction_type']);
        if (! in_array($type, ['credit', 'debit'], true)) {
            throw new InvalidArgumentException("Unknown CoinDCX entry type {$type}.");
        }
        $amount = $this->canonical((string) $row['amount']);
        if (bccomp($amount, '0', 12) < 0) {
            throw new InvalidArgumentException('A CoinDCX entry amount is never negative; the type gives the sign.');
        }
        $signed = $type === 'debit' ? bcsub('0', $amount, 12) : $amount;
        $reason = (string) $row['reason'];
        $kind = match ($reason) {
            'by_universal_wallet' => $type === 'credit' ? TransactionKind::Deposit : TransactionKind::Withdrawal,
            'by_futures_order' => TransactionKind::Trading,
            default => TransactionKind::Other,
        };
        $ms = (int) $row['created_at'];
        $currency = strtoupper((string) $row['currency']);

        return new BrokerTransactionData(
            currency: $currency,
            occurredAt: CarbonImmutable::createFromTimestampMsUTC($ms),
            kind: $kind,
            amount: $signed,
            brokerReason: $reason,
            fingerprint: implode('|', [self::BROKER, self::PRODUCT, $currency, $ms, $type, $amount, $reason]),
        );
    }

    private function canonical(string $v): string
    {
        $v = trim($v);
        if (! is_numeric($v)) {
            throw new InvalidArgumentException("Not a number: {$v}");
        }
        if (stripos($v, 'e') !== false) {
            $v = sprintf('%.12F', (float) $v);
        }

        return bcadd($v, '0', 12);
    }
}
