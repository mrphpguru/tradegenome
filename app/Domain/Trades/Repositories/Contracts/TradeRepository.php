<?php

namespace App\Domain\Trades\Repositories\Contracts;

use App\Domain\Trades\DTOs\TradeData;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface TradeRepository
{
    public function create(TradeData $data): Trade;

    public function update(Trade $trade, array $attributes): Trade;

    public function findById(int $id): ?Trade;

    public function findByIdForUser(int $id, int $userId): ?Trade;

    public function paginateForUser(int $userId, int $perPage = 25): LengthAwarePaginator;

    public function countForUser(int $userId): int;

    public function countForUserByStatus(int $userId, TradeStatus $status): int;

    public function recentForUser(int $userId, int $limit = 5): Collection;

    /**
     * Returns aggregate trade statistics for the user.
     *
     * @return array{
     *   total:int, open:int, closed:int, cancelled:int,
     *   winners:int, losers:int,
     *   total_pnl:string, avg_win:string, avg_loss:string,
     *   best_pnl:string, worst_pnl:string,
     * }
     */
    public function aggregatesForUser(int $userId): array;
}
