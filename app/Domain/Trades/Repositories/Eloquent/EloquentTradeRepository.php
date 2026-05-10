<?php

namespace App\Domain\Trades\Repositories\Eloquent;

use App\Domain\Trades\DTOs\TradeData;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class EloquentTradeRepository implements TradeRepository
{
    public function create(TradeData $data): Trade
    {
        return Trade::create($data->toArray());
    }

    public function update(Trade $trade, array $attributes): Trade
    {
        $trade->fill($attributes);
        $trade->save();

        return $trade->refresh();
    }

    public function findById(int $id): ?Trade
    {
        return Trade::find($id);
    }

    public function findByIdForUser(int $id, int $userId): ?Trade
    {
        return Trade::query()
            ->where('id', $id)
            ->where('user_id', $userId)
            ->first();
    }

    public function paginateForUser(int $userId, int $perPage = 25): LengthAwarePaginator
    {
        return Trade::query()
            ->where('user_id', $userId)
            ->orderByDesc('opened_at')
            ->paginate($perPage);
    }

    public function countForUser(int $userId): int
    {
        return Trade::query()->where('user_id', $userId)->count();
    }

    public function countForUserByStatus(int $userId, TradeStatus $status): int
    {
        return Trade::query()
            ->where('user_id', $userId)
            ->where('status', $status->value)
            ->count();
    }

    public function recentForUser(int $userId, int $limit = 5): Collection
    {
        return Trade::query()
            ->where('user_id', $userId)
            ->orderByDesc('opened_at')
            ->limit($limit)
            ->get();
    }

    public function aggregatesForUser(int $userId): array
    {
        $row = Trade::query()
            ->where('user_id', $userId)
            ->selectRaw('
                COUNT(*) AS total,
                SUM(CASE WHEN status = "open"      THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status = "closed"    THEN 1 ELSE 0 END) AS closed_count,
                SUM(CASE WHEN status = "cancelled" THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN status = "closed" AND pnl > 0 THEN 1 ELSE 0 END) AS winners,
                SUM(CASE WHEN status = "closed" AND pnl < 0 THEN 1 ELSE 0 END) AS losers,
                COALESCE(SUM(CASE WHEN status = "closed" THEN pnl ELSE 0 END), 0) AS total_pnl,
                COALESCE(AVG(CASE WHEN status = "closed" AND pnl > 0 THEN pnl ELSE NULL END), 0) AS avg_win,
                COALESCE(AVG(CASE WHEN status = "closed" AND pnl < 0 THEN pnl ELSE NULL END), 0) AS avg_loss,
                COALESCE(MAX(CASE WHEN status = "closed" THEN pnl ELSE NULL END), 0) AS best_pnl,
                COALESCE(MIN(CASE WHEN status = "closed" THEN pnl ELSE NULL END), 0) AS worst_pnl
            ')
            ->first();

        return [
            'total'      => (int) ($row->total ?? 0),
            'open'       => (int) ($row->open_count ?? 0),
            'closed'     => (int) ($row->closed_count ?? 0),
            'cancelled'  => (int) ($row->cancelled_count ?? 0),
            'winners'    => (int) ($row->winners ?? 0),
            'losers'     => (int) ($row->losers ?? 0),
            'total_pnl'  => (string) ($row->total_pnl ?? '0'),
            'avg_win'    => (string) ($row->avg_win   ?? '0'),
            'avg_loss'   => (string) ($row->avg_loss  ?? '0'),
            'best_pnl'   => (string) ($row->best_pnl  ?? '0'),
            'worst_pnl'  => (string) ($row->worst_pnl ?? '0'),
        ];
    }
}
