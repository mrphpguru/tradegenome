<?php

namespace App\Http\Controllers\Internal;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Reports\SetupOutcomesReport;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\DTOs\BrokerFillData;
use App\Domain\Execution\DTOs\BrokerTradeData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\FundingWallet;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\SentinelSetup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\BrokerTradeSyncService;
use App\Domain\Execution\Services\TradeTicketService;
use App\Domain\Execution\Support\SentinelLink;
use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Services\JournalEntryService;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\AuthorizesSentinelKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The Sentinel trade ticket (viewer server -> Laravel, machine to machine; 33_JOURNAL_TRADE_REVIEW.md §8). Shared-secret
 * authenticated like the candle ingest (X-Sentinel-Key) and bound to one journal account (config sentinel.journal):
 * it can list that account's active strategy versions and open ticket trades, open a trade, add exit fills and add a
 * note to a trade's journal entry — nothing else. Every write goes through TradeTicketService -> ExecutionService.
 */
final class SentinelTradeController extends Controller
{
    use AuthorizesSentinelKey;

    public function __construct(
        private readonly TradeTicketService $ticket,
        private readonly BrokerTradeSyncService $sync,
        private readonly JournalEntryService $journal,
        private readonly AnalyticsService $analytics,
    ) {}

    /**
     * Real closed CoinDCX trades split by setup / wallet / setup_wallet / symbol (66_TRADE_SETUP_TAG.md), for Sentinel's
     * Telegram reviews and questions. `from` / `to` are dates in the account's timezone (to inclusive); default: the last
     * 30 days. Read-only, through the analytics facade.
     */
    public function setupOutcomes(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'by' => ['nullable', Rule::in(SetupOutcomesReport::DIMENSIONS)],
            'setup' => ['nullable', Rule::in([...array_column(SentinelSetup::cases(), 'value'), SetupOutcomesReport::UNTAGGED])],
            'wallet' => ['nullable', Rule::enum(FundingWallet::class)],
            'symbol' => ['nullable', 'string', 'max:32'],
        ]);
        $tz = (string) (User::query()->whereKey($userId)->value('timezone') ?: 'Asia/Kolkata');
        $to = isset($v['to']) ? CarbonImmutable::parse($v['to'], $tz)->addDay()->startOfDay() : CarbonImmutable::now($tz)->addDay()->startOfDay();
        $from = isset($v['from']) ? CarbonImmutable::parse($v['from'], $tz)->startOfDay() : $to->subDays(30);
        abort_unless($from->lt($to), 422, 'from must be before to.');
        $label = $from->toDateString().' to '.$to->subDay()->toDateString();
        $result = $this->analytics->setupOutcomes(new Period($from, $to, PeriodGranularity::Custom, $label),
            new Scope($userId, symbol: isset($v['symbol']) ? strtoupper($v['symbol']) : null),
            $v['by'] ?? 'setup', $v['setup'] ?? null, $v['wallet'] ?? null, BrokerTradeSyncService::SOURCE_COINDCX);

        return response()->json($result->toArray());
    }

    /** Tags one synced broker trade by its key (an older trade, tagged later from Telegram). */
    public function tag(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'setup' => ['required', Rule::enum(SentinelSetup::class)],
            'setup_key' => ['nullable', 'string', 'max:64'],
            'opened_by' => ['nullable', Rule::in(StrategyExecution::OPENED_BY)],
        ]);
        $e = $this->sync->tagTrade($userId, $v['key'], SentinelSetup::from($v['setup']), $v['setup_key'] ?? null, $v['opened_by'] ?? null);
        abort_if($e === null, 404, 'No trade with that key in the journal yet.');

        return response()->json(['trade' => ['id' => $e->id, 'setup' => $e->sentinel_setup, 'opened_by' => $e->opened_by,
            'status' => $e->status->value]]);
    }

    /** Recent CoinDCX trades with no setup tag yet, newest first (so the trader can tag them from Telegram). */
    public function untagged(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $days = max(1, min(90, (int) $request->query('days', 14)));
        $rows = StrategyExecution::query()->where('user_id', $userId)->where('imported_from', BrokerTradeSyncService::SOURCE_COINDCX)
            ->whereNull('sentinel_setup')->where('status', '!=', ExecutionStatus::Voided->value)
            ->where('opened_at', '>=', CarbonImmutable::now()->subDays($days))->orderByDesc('opened_at')->limit(20)->get();

        return response()->json(['trades' => $rows->map(fn (StrategyExecution $e) => [
            'id' => $e->id, 'key' => $e->dedup_key, 'symbol' => $e->symbol, 'direction' => $e->direction->value,
            'wallet' => $e->funding_wallet, 'status' => $e->status->value, 'quantity' => $e->planned_quantity,
            'entry' => $e->planned_entry, 'realized_pnl' => $e->realized_pnl, 'opened_at' => $e->opened_at?->toIso8601String(),
        ])->values()]);
    }

    /**
     * The newest trades (open and closed, voided left out), newest first, for TradeGenome Lens ("my last trades",
     * doc 97). `limit` 1–50, default 20. Read-only.
     */
    public function recent(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $rows = StrategyExecution::query()->where('user_id', $userId)->where('status', '!=', ExecutionStatus::Voided->value)
            ->whereNotNull('opened_at')->orderByDesc('opened_at')->orderByDesc('id')->limit($v['limit'] ?? 20)->get();

        return response()->json(['trades' => $rows->map(fn (StrategyExecution $e) => [
            'id' => $e->id, 'symbol' => $e->symbol, 'direction' => $e->direction->value, 'status' => $e->status->value,
            'setup' => $e->sentinel_setup, 'wallet' => $e->funding_wallet, 'currency' => $e->currency,
            'opened_at' => $e->opened_at?->toIso8601String(), 'closed_at' => $e->closed_at?->toIso8601String(),
            'realized_pnl' => $e->realized_pnl, 'realized_r' => $e->realized_r,
        ])->values()]);
    }

    public function strategies(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $versions = StrategyVersion::query()->with('strategy')->where('is_active', true)
            ->whereHas('strategy', fn ($q) => $q->where('user_id', $userId)->whereNull('archived_at'))->get();

        return response()->json(['strategies' => $versions->map(fn (StrategyVersion $v) => [
            'version_id' => $v->id, 'name' => $v->strategy->name, 'version' => $v->version_number])->values()]);
    }

    public function open(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $symbol = SentinelLink::key((string) $request->query('symbol', ''));
        $rows = StrategyExecution::query()->with('legs')->where('user_id', $userId)->where('status', ExecutionStatus::Open)
            ->where('time_basis', StrategyExecution::TIME_BASIS_UTC)->orderBy('opened_at')->get()
            ->filter(fn (StrategyExecution $e) => SentinelLink::key((string) $e->symbol) === $symbol);

        return response()->json(['trades' => $rows->map(fn (StrategyExecution $e) => [
            'id' => $e->id, 'symbol' => $e->symbol, 'direction' => $e->direction->value,
            'open_quantity' => $this->ticket->openQuantity($e), 'opened_at' => $e->opened_at?->toIso8601String(),
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'strategy_version_id' => ['required', 'integer'],
            'symbol' => ['required', 'string', 'max:32'],
            'side' => ['required', Rule::in(['long', 'short'])],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'price' => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date'],
            'fee' => ['nullable', 'numeric', 'gte:0'],
            'stop' => ['nullable', 'numeric', 'gt:0'],
            'target' => ['nullable', 'numeric', 'gt:0'],
            'environment' => ['required', Rule::in(['live', 'paper'])],
            'order_id' => ['nullable', 'string', 'max:64'],
        ]);
        abort_unless(StrategyVersion::query()->whereKey((int) $v['strategy_version_id'])->where('is_active', true)
            ->whereHas('strategy', fn ($q) => $q->where('user_id', $userId))->exists(), 422, 'Unknown strategy for the journal account.');
        $at = $this->instant($v['executed_at']);

        $e = $this->ticket->open($userId, (int) $v['strategy_version_id'], $v['symbol'], Direction::from($v['side']),
            (string) $v['quantity'], (string) $v['price'], $at, $this->num($v['fee'] ?? null), $this->num($v['stop'] ?? null),
            $this->num($v['target'] ?? null), ExecutionEnvironment::from($v['environment']), $v['order_id'] ?? null);

        return response()->json(['trade' => ['id' => $e->id, 'status' => $e->status->value]], 201);
    }

    public function fill(Request $request, int $execution): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
            'price' => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date'],
            'fee' => ['nullable', 'numeric', 'gte:0'],
            'kind' => ['required', Rule::in(['exit', 'target', 'stop'])],
            'order_id' => ['nullable', 'string', 'max:64'],
        ]);
        $e = StrategyExecution::query()->whereKey($execution)->where('user_id', $userId)->firstOrFail();
        try {
            $e = $this->ticket->exit($e, (string) $v['quantity'], (string) $v['price'], $this->instant($v['executed_at']),
                $this->num($v['fee'] ?? null), LegKind::from($v['kind']), $v['order_id'] ?? null);
        } catch (InvalidArgumentException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json(['trade' => ['id' => $e->id, 'status' => $e->status->value]]);
    }

    /**
     * A note from a Telegram reply (60_TRADE_DECISIONS.md), added to the end of the trade's journal notes. The upsert
     * writes every field, so the entry's other fields are passed back unchanged.
     */
    public function note(Request $request, int $execution): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate(['text' => ['required', 'string', 'max:2000']]);
        $e = StrategyExecution::query()->with('journalEntry')->whereKey($execution)->where('user_id', $userId)->firstOrFail();
        $old = $e->journalEntry;
        $this->journal->save(new JournalEntryData(
            executionId: $e->id,
            setupType: $old?->setup_type,
            confidenceRating: $old?->confidence_rating,
            emotionBefore: $old?->emotion_before,
            emotionAfter: $old?->emotion_after,
            executionNotes: trim(($old?->execution_notes ?? '')."\n".$v['text']),
            mistakes: $old?->mistakes,
            lessons: $old?->lessons,
        ));

        return response()->json(['trade' => ['id' => $e->id]]);
    }

    /**
     * A broker trade, flat to flat, synced idempotently (36_COINDCX_ACCOUNT_SYNC.md P2): created on first sight by its
     * key, then only fills of orders not yet on it are added. Sending it again changes nothing.
     */
    public function sync(Request $request): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $v = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'strategy_version_id' => ['required', 'integer'],
            'symbol' => ['required', 'string', 'max:32'],
            'side' => ['required', Rule::in(['long', 'short'])],
            'stop' => ['nullable', 'numeric', 'gt:0'],
            'target' => ['nullable', 'numeric', 'gt:0'],
            'fills' => ['required', 'array', 'min:1', 'max:500'],
            'fills.*.order_id' => ['required', 'string', 'max:64'],
            'fills.*.kind' => ['required', Rule::in(['entry', 'scale_in', 'partial_exit', 'exit'])],
            'fills.*.quantity' => ['required', 'numeric', 'gt:0'],
            'fills.*.price' => ['required', 'numeric', 'gt:0'],
            'fills.*.fee' => ['required', 'numeric', 'gte:0'],
            'fills.*.executed_at' => ['required', 'date'],
            'wallet' => ['nullable', Rule::enum(FundingWallet::class)],
            'setup' => ['nullable', Rule::enum(SentinelSetup::class)],
            'setup_key' => ['nullable', 'string', 'max:64'],
            'opened_by' => ['nullable', Rule::in(StrategyExecution::OPENED_BY)],
        ]);
        abort_unless(StrategyVersion::query()->whereKey((int) $v['strategy_version_id'])
            ->whereHas('strategy', fn ($q) => $q->where('user_id', $userId))->exists(), 422, 'Unknown strategy for the journal account.');
        try {
            $out = $this->sync->sync($userId, new BrokerTradeData(
                key: $v['key'], strategyVersionId: (int) $v['strategy_version_id'], symbol: $v['symbol'],
                direction: Direction::from($v['side']), stop: $this->num($v['stop'] ?? null), target: $this->num($v['target'] ?? null),
                fills: array_map(fn (array $f) => new BrokerFillData(orderId: $f['order_id'], kind: LegKind::from($f['kind']),
                    quantity: (string) $f['quantity'], price: (string) $f['price'], fee: (string) $f['fee'],
                    executedAt: $this->instant($f['executed_at'])), array_values($v['fills'])),
                wallet: isset($v['wallet']) ? FundingWallet::from($v['wallet']) : null,
                setup: isset($v['setup']) ? SentinelSetup::from($v['setup']) : null,
                setupKey: $v['setup_key'] ?? null,
            ));
        } catch (InvalidArgumentException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
        $e = $this->sync->markOpenedBy($out['execution'], $v['opened_by'] ?? null);

        return response()->json(['trade' => ['id' => $e->id, 'status' => $e->status->value, 'added' => $out['added'],
            'realized_pnl' => $e->realized_pnl]]);
    }

    private function instant(string $iso): CarbonImmutable
    {
        $at = CarbonImmutable::parse($iso)->setTimezone('UTC');
        abort_if($at->gt(CarbonImmutable::now('UTC')->addMinute()), 422, 'The fill time is in the future.');

        return $at;
    }

    private function num(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : (string) $v;
    }
}
