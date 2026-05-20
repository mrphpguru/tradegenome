<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Legacy-shaped trade fixture for Phase 5 migration testing.
 *
 * Writes directly to the `trades` flat-log table. Knobs are intentionally
 * permissive so anomalous variants can break invariants on purpose:
 * direction-vs-pnl mismatches, status-vs-exit_price inconsistencies,
 * qty=0 rows, missing closed_at on closed trades, etc.
 */
final class LegacyTradeFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        User $user,
        string $symbol,
        Market $market,
        TradeSide $side,
        TradeStatus $status,
        string $quantity,
        string $entryPrice,
        ?string $exitPrice,
        ?string $pnl,
        CarbonImmutable $openedAt,
        ?CarbonImmutable $closedAt,
        string $scenario,
        string $persona,
        ?string $stopLoss = null,
        ?string $takeProfit = null,
        ?string $notes = null,
        array $payload = [],
    ): Trade {
        $trade = Trade::query()->create([
            'user_id'     => $user->id,
            'symbol'      => $symbol,
            'market'      => $market->value,
            'side'        => $side->value,
            'quantity'    => $quantity,
            'entry_price' => $entryPrice,
            'exit_price'  => $exitPrice,
            'stop_loss'   => $stopLoss,
            'take_profit' => $takeProfit,
            'pnl'         => $pnl,
            'status'      => $status->value,
            'opened_at'   => $openedAt,
            'closed_at'   => $closedAt,
            'notes'       => $notes,
        ]);

        $this->recorder->record($trade, $scenario, $persona, $payload, $openedAt);

        return $trade;
    }
}
