<?php

namespace App\Domain\Seeds\Scenarios\Legacy;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalScenario;
use App\Domain\Seeds\Fixtures\LegacyTradeFixture;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Models\User;

final class LegacyCleanTraderScenario implements CanonicalScenario
{
    public const ID = 'legacy_clean_trader';
    public const PERSONA = 'legacy_clean_trader';

    public function __construct(private readonly LegacyTradeFixture $legacy)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function description(): string
    {
        return 'Five legacy `trades` rows that migrate cleanly to the modern execution schema. No anomalies — every row has consistent side/direction, sensible pnl, valid status, and complete timestamps.';
    }

    public function expectedSignals(): array
    {
        return [];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'legacy_trades_total', 'approximate_value' => 5],
            ['key' => 'legacy_trades_anomalous', 'approximate_value' => 0],
        ];
    }

    public function tags(): array
    {
        return ['legacy', 'phase_5'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $trades = [
            ['day' => 60, 'symbol' => 'NIFTY', 'side' => TradeSide::Buy,  'qty' => '10', 'entry' => '22100', 'exit' => '22250', 'pnl' => '1500'],
            ['day' => 52, 'symbol' => 'NIFTY', 'side' => TradeSide::Sell, 'qty' => '10', 'entry' => '22400', 'exit' => '22300', 'pnl' => '1000'],
            ['day' => 45, 'symbol' => 'BANKNIFTY', 'side' => TradeSide::Buy, 'qty' => '5', 'entry' => '47800', 'exit' => '48050', 'pnl' => '1250'],
            ['day' => 38, 'symbol' => 'NIFTY', 'side' => TradeSide::Buy,  'qty' => '10', 'entry' => '22500', 'exit' => '22420', 'pnl' => '-800'],
            ['day' => 31, 'symbol' => 'GOLD',   'side' => TradeSide::Buy,  'qty' => '1',  'entry' => '72000', 'exit' => '72180', 'pnl' => '180'],
        ];

        foreach ($trades as $ordinal => $row) {
            $dayOffset = -$row['day'];
            $openedAt = $clock->sessionOpen($dayOffset)->addMinutes(35);
            $closedAt = $openedAt->addHours(2);

            $this->legacy->create(
                user: $user,
                symbol: $row['symbol'],
                market: $row['symbol'] === 'GOLD' ? Market::MCX : Market::NSE,
                side: $row['side'],
                status: TradeStatus::Closed,
                quantity: $row['qty'],
                entryPrice: $row['entry'],
                exitPrice: $row['exit'],
                pnl: $row['pnl'],
                openedAt: $openedAt,
                closedAt: $closedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_index' => $ordinal + 1, 'anomaly' => null],
            );
        }
    }
}
