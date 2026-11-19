<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\AccountSyncResult;
use App\Domain\Account\DTOs\BrokerAccountSyncData;
use App\Domain\Account\Enums\TransactionSource;
use App\Domain\Account\Repositories\Contracts\AccountRepository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stores one broker read (docs/ACC-1_ACCOUNT_LEDGER.md §3): an account per wallet currency, the wallet entries not
 * stored yet, and the day's broker balance. Idempotent: the same read sent again adds nothing.
 *
 * The broker gives no entry id, so a row is known by its fingerprint plus its place among identical fingerprints in
 * the read (#1, #2, ...): two equal entries in the same millisecond stay two rows, and a re-sent read finds both.
 */
final class AccountSyncService
{
    public function __construct(private readonly AccountRepository $accounts) {}

    public function ingest(BrokerAccountSyncData $data): AccountSyncResult
    {
        $tz = (string) (User::query()->whereKey($data->userId)->value('timezone') ?: config('app.timezone'));

        return DB::transaction(function () use ($data, $tz) {
            $ids = [];
            $account = function (string $currency, ?string $externalId = null) use (&$ids, $data): int {
                return $ids[$currency] ??= $this->accounts->findOrCreateAccount($data->userId, $data->broker, $data->product,
                    $currency, $this->name($data->broker, $data->product, $currency), $externalId)->id;
            };
            foreach ($data->wallets as $w) {
                $id = $account($w->currency, $w->externalId);
                $this->accounts->saveSnapshot($data->userId, $id, $data->readAt->setTimezone($tz)->toDateString(),
                    $w->balance, $w->locked, $w->available, $data->readAt);
            }
            $seen = [];
            $rows = [];
            foreach ($data->transactions as $t) {
                $n = $seen[$t->fingerprint] = ($seen[$t->fingerprint] ?? 0) + 1;
                $rows[] = [
                    'trading_account_id' => $account($t->currency),
                    'occurred_at' => $t->occurredAt->setTimezone('UTC'),
                    'kind' => $t->kind->value,
                    'amount' => $t->amount,
                    'source' => TransactionSource::Broker->value,
                    'broker_reason' => $t->brokerReason,
                    'dedup_key' => substr(sha1($t->fingerprint), 0, 40).'#'.$n,
                ];
            }
            $added = $this->accounts->addTransactions($data->userId, $rows);
            $entries = array_map(fn ($e) => [
                'trading_account_id' => $account($e->currency),
                'occurred_at' => $e->occurredAt->setTimezone('UTC'),
                'pair' => $e->pair,
                'stage' => $e->stage,
                'pnl' => $e->pnl,
                'fee' => $e->fee,
                'position_id' => $e->positionId,
                'broker_ref' => $e->brokerRef,
            ], $data->tradeEntries);

            return new AccountSyncResult(count($ids), count($rows), $added, $this->accounts->addTradeEntries($data->userId, $entries));
        });
    }

    private function name(string $broker, string $product, string $currency): string
    {
        $b = $broker === 'coindcx' ? 'CoinDCX' : ucfirst($broker);

        return "{$b} {$product} · {$currency}";
    }
}
