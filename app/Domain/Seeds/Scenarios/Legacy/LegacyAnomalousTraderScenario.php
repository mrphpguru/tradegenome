<?php

namespace App\Domain\Seeds\Scenarios\Legacy;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalScenario;
use App\Domain\Seeds\Fixtures\LegacyTradeFixture;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Models\User;

/**
 * Substrate for Phase 5 anomaly halting. Each row intentionally
 * violates a different invariant so the migrator's anomaly detection
 * can be exercised. Per `docs/LEGACY_CUTOVER.md` step 5b, the migrator
 * MUST halt before proceeding when any of these anomalies are present.
 */
final class LegacyAnomalousTraderScenario implements CanonicalScenario
{
    public const ID = 'legacy_anomalous_trader';
    public const PERSONA = 'legacy_anomalous_trader';

    public function __construct(private readonly LegacyTradeFixture $legacy)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function description(): string
    {
        return 'Five legacy `trades` rows, each intentionally violating one Phase 5 migration invariant: direction-vs-pnl disagreement, status-vs-exit_price mismatch, qty=0, missing closed_at, missing exit_price on closed trade.';
    }

    public function expectedSignals(): array
    {
        return [];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'legacy_trades_total', 'approximate_value' => 5],
            ['key' => 'legacy_trades_anomalous', 'approximate_value' => 5],
        ];
    }

    public function tags(): array
    {
        return ['legacy', 'anomalous', 'phase_5'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $anomalies = [
            [
                'description' => 'direction_pnl_mismatch: buy with exit > entry but pnl negative',
                'day' => 70, 'symbol' => 'NIFTY', 'side' => TradeSide::Buy,
                'status' => TradeStatus::Closed,
                'qty' => '10', 'entry' => '22000', 'exit' => '22200', 'pnl' => '-500',
                'has_closed_at' => true,
            ],
            [
                'description' => 'status_open_with_exit_price',
                'day' => 64, 'symbol' => 'NIFTY', 'side' => TradeSide::Buy,
                'status' => TradeStatus::Open,
                'qty' => '10', 'entry' => '22300', 'exit' => '22350', 'pnl' => null,
                'has_closed_at' => false,
            ],
            [
                'description' => 'zero_quantity',
                'day' => 58, 'symbol' => 'BANKNIFTY', 'side' => TradeSide::Sell,
                'status' => TradeStatus::Closed,
                'qty' => '0', 'entry' => '48000', 'exit' => '47900', 'pnl' => '0',
                'has_closed_at' => true,
            ],
            [
                'description' => 'closed_without_closed_at_timestamp',
                'day' => 50, 'symbol' => 'NIFTY', 'side' => TradeSide::Buy,
                'status' => TradeStatus::Closed,
                'qty' => '10', 'entry' => '22500', 'exit' => '22600', 'pnl' => '1000',
                'has_closed_at' => false,
            ],
            [
                'description' => 'closed_without_exit_price',
                'day' => 43, 'symbol' => 'GOLD', 'side' => TradeSide::Buy,
                'status' => TradeStatus::Closed,
                'qty' => '1', 'entry' => '72100', 'exit' => null, 'pnl' => null,
                'has_closed_at' => true,
            ],
        ];

        foreach ($anomalies as $ordinal => $row) {
            $dayOffset = -$row['day'];
            $openedAt = $clock->sessionOpen($dayOffset)->addMinutes(30);
            $closedAt = $row['has_closed_at'] ? $openedAt->addHours(2) : null;

            $this->legacy->create(
                user: $user,
                symbol: $row['symbol'],
                market: $row['symbol'] === 'GOLD' ? Market::MCX : Market::NSE,
                side: $row['side'],
                status: $row['status'],
                quantity: $row['qty'],
                entryPrice: $row['entry'],
                exitPrice: $row['exit'],
                pnl: $row['pnl'],
                openedAt: $openedAt,
                closedAt: $closedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_index' => $ordinal + 1, 'anomaly' => $row['description']],
            );
        }
    }
}
