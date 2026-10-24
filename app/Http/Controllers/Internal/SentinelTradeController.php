<?php

namespace App\Http\Controllers\Internal;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\TradeTicketService;
use App\Domain\Execution\Support\SentinelLink;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The Sentinel trade ticket (viewer server -> Laravel, machine to machine; 33_JOURNAL_TRADE_REVIEW.md §8). Shared-secret
 * authenticated like the candle ingest (X-Sentinel-Key) and bound to one journal account (config sentinel.journal):
 * it can list that account's active strategy versions and open ticket trades, open a trade and add exit fills —
 * nothing else. Every write goes through TradeTicketService -> ExecutionService.
 */
final class SentinelTradeController extends Controller
{
    public function __construct(private readonly TradeTicketService $ticket) {}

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

    private function authorizeKey(Request $request): int
    {
        $secret = (string) config('sentinel.journal.key');
        $userId = (int) config('sentinel.journal.user_id');
        if ($secret === '' || $userId <= 0 || ! hash_equals($secret, (string) $request->header('X-Sentinel-Key', ''))) {
            abort(401, 'Invalid Sentinel key.');
        }

        return $userId;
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
