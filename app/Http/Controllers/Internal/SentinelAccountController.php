<?php

namespace App\Http\Controllers\Internal;

use App\Domain\Account\Brokers\CoinDcxPositionEntryMapper;
use App\Domain\Account\Brokers\CoinDcxWalletEntryMapper;
use App\Domain\Account\DTOs\BrokerAccountSyncData;
use App\Domain\Account\DTOs\BrokerWalletData;
use App\Domain\Account\Services\AccountGlance;
use App\Domain\Account\Services\AccountSyncService;
use App\Domain\Account\Services\CapitalOverview;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\AuthorizesSentinelKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The broker's wallets and wallet entries, sent by Sentinel's account-sync job (machine to machine, shared key), into
 * the trading-account ledger (docs/ACC-1_ACCOUNT_LEDGER.md §3). Idempotent: a re-sent entry is not added twice.
 */
final class SentinelAccountController extends Controller
{
    use AuthorizesSentinelKey;

    public function __construct(
        private readonly AccountSyncService $sync,
        private readonly CoinDcxWalletEntryMapper $coindcx,
        private readonly CoinDcxPositionEntryMapper $positions,
        private readonly AccountGlance $glance,
        private readonly CapitalOverview $capital,
    ) {}

    /**
     * The account in a few facts for TradeGenome Lens (doc 97): every account's balance, result today / this week /
     * this month with fees and funding, distance below the best result so far; plus the INR total and what is open.
     * Read-only.
     */
    public function summary(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $tz = (string) (User::query()->whereKey($userId)->value('timezone') ?: 'Asia/Kolkata');
        $capital = $this->capital->build($userId, $tz);

        return response()->json([
            'timezone' => $tz,
            'total_inr' => $capital['totalInr'],
            'unconverted' => $capital['unconverted'],
            'open' => $capital['open'],
            'accounts' => $this->glance->build($userId, $tz),
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'broker' => ['required', 'in:coindcx'],
            'read_at' => ['required', 'integer', 'min:1'],             // epoch ms
            'wallets' => ['present', 'array', 'max:20'],
            'wallets.*.currency' => ['required', 'string', 'alpha', 'max:8'],
            'wallets.*.balance' => ['required', 'numeric'],
            'wallets.*.locked' => ['nullable', 'numeric'],
            'wallets.*.available' => ['nullable', 'numeric'],
            'wallets.*.wallet_id' => ['nullable', 'string', 'max:64'],
            'transactions' => ['present', 'array', 'max:20000'],
            'transactions.*.currency' => ['required', 'string', 'alpha', 'max:8'],
            'transactions.*.transaction_type' => ['required', 'in:credit,debit'],
            'transactions.*.amount' => ['required', 'numeric', 'gte:0'],
            'transactions.*.reason' => ['required', 'string', 'max:64'],
            'transactions.*.created_at' => ['required', 'integer', 'min:1'],
            // the broker's P&L / fee / funding breakdown (positions/transactions), optional
            'trade_entries' => ['sometimes', 'array', 'max:50000'],
            'trade_entries.*.fill_id' => ['required', 'string', 'max:64'],
            'trade_entries.*.margin_currency_short_name' => ['required', 'string', 'alpha', 'max:8'],
            'trade_entries.*.pair' => ['required', 'string', 'max:32'],
            'trade_entries.*.stage' => ['required', 'string', 'max:24'],
            'trade_entries.*.amount' => ['required', 'numeric'],
            'trade_entries.*.fee_amount' => ['nullable', 'numeric', 'gte:0'],
            'trade_entries.*.position_id' => ['nullable', 'string', 'max:64'],
            'trade_entries.*.created_at' => ['required', 'integer', 'min:1'],
        ]);
        try {
            $entries = array_map(fn (array $t) => $this->coindcx->map($t), $v['transactions']);
            $tradeEntries = array_map(fn (array $t) => $this->positions->map($t), $v['trade_entries'] ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $wallets = array_map(fn (array $w) => new BrokerWalletData(strtoupper($w['currency']), (string) $w['balance'],
            (string) ($w['locked'] ?? '0'), (string) ($w['available'] ?? '0'), $w['wallet_id'] ?? null), $v['wallets']);

        $result = $this->sync->ingest(new BrokerAccountSyncData($userId, CoinDcxWalletEntryMapper::BROKER,
            CoinDcxWalletEntryMapper::PRODUCT, CarbonImmutable::createFromTimestampMsUTC((int) $v['read_at']), $wallets, $entries, $tradeEntries));

        return response()->json(['account' => $result->toArray()]);
    }
}
