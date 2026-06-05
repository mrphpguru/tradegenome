<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\DTOs\ContractNoteFill;
use App\Domain\BrokerImport\DTOs\ContractSummaryLine;
use App\Domain\BrokerImport\Services\FillAggregator;
use App\Domain\BrokerImport\Symbols\KotakContractSymbolParser;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegSide;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class FillAggregatorTest extends TestCase
{
    private FillAggregator $aggregator;

    protected function setUp(): void
    {
        $this->aggregator = new FillAggregator(new KotakContractSymbolParser());
    }

    private function fill(string $instrument, LegSide $side, int $qty, string $price, ?string $time = null, string $exchange = 'NSE'): ContractNoteFill
    {
        return new ContractNoteFill(
            instrument: $instrument,
            exchange: $exchange,
            side: $side,
            quantity: $qty,
            price: $price,
            tradeTime: $time !== null ? CarbonImmutable::parse('2026-05-20 '.$time, 'Asia/Kolkata') : null,
            orderNo: null,
            tradeNo: null,
        );
    }

    private const NIFTY = 'OPTIDX NIFTY 26/MAY/26 23500 CE';

    public function test_simple_long_round_trip(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 75, '202.80', '09:17:05'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '216.60', '09:45:12'),
        ]);

        $this->assertSame([], $result->carryForward);
        $this->assertCount(1, $result->rows);

        $row = $result->rows[0];
        $this->assertSame('NIFTY', $row->underlying);
        $this->assertSame(23500, $row->strike);
        $this->assertSame('CALL', $row->optType);
        $this->assertSame('NSE', $row->exchange);
        $this->assertSame(Direction::Long, $row->direction);
        $this->assertSame('202.80000000', $row->buyAvgPrice);
        $this->assertSame('216.60000000', $row->sellAvgPrice);
        $this->assertSame('1035.00000000', $row->realizedPnl);
        $this->assertSame('2026-05-20 09:17:05', $row->openedAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-20 09:45:12', $row->closedAt->format('Y-m-d H:i:s'));
    }

    public function test_scaling_in_collapses_to_weighted_average(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 50, '100.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Buy, 50, '110.00', '09:10:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 100, '120.00', '09:30:00'),
        ]);

        $row = $result->rows[0];
        $this->assertSame(100, $row->buyQty);
        $this->assertSame('105.00000000', $row->buyAvgPrice);
        $this->assertSame('1500.00000000', $row->realizedPnl);
    }

    public function test_long_then_short_splits_into_two_positions(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 75, '200.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '210.00', '09:30:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '215.00', '10:00:00'),
            $this->fill(self::NIFTY, LegSide::Buy, 75, '205.00', '10:30:00'),
        ]);

        $this->assertCount(2, $result->rows);
        $this->assertSame(Direction::Long, $result->rows[0]->direction);
        $this->assertSame('750.00000000', $result->rows[0]->realizedPnl);
        $this->assertSame(Direction::Short, $result->rows[1]->direction);
        $this->assertSame('750.00000000', $result->rows[1]->realizedPnl);
    }

    public function test_single_fill_crossing_zero_is_split(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 75, '200.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 150, '210.00', '09:30:00'),
            $this->fill(self::NIFTY, LegSide::Buy, 75, '205.00', '10:00:00'),
        ]);

        $this->assertCount(2, $result->rows);
        $this->assertSame('750.00000000', $result->rows[0]->realizedPnl);
        $this->assertSame(Direction::Short, $result->rows[1]->direction);
        $this->assertSame('375.00000000', $result->rows[1]->realizedPnl);
    }

    public function test_unclosed_position_is_reported_as_carry_forward(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 100, '200.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 40, '210.00', '09:30:00'),
        ]);

        $this->assertSame([], $result->rows);
        $this->assertCount(1, $result->carryForward);
        $this->assertSame(60, $result->carryForward[0]->netQuantity);
        $this->assertSame(LegSide::Buy, $result->carryForward[0]->side);
    }

    public function test_mcx_exchange_is_carried_through(): void
    {
        $gas = 'OPTFUT NATURALGAS 22/MAY/26 300 CE';
        $result = $this->aggregator->aggregate([
            $this->fill($gas, LegSide::Buy, 1, '0.85', '22:57:52', 'MCX'),
            $this->fill($gas, LegSide::Sell, 1, '0.95', '23:05:28', 'MCX'),
        ]);

        $this->assertSame('MCX', $result->rows[0]->exchange);
        $this->assertSame('NATURALGAS', $result->rows[0]->underlying);
    }

    public function test_weighted_average_truncates_not_rounds(): void
    {
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 1, '100.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Buy, 2, '101.00', '09:01:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 3, '120.00', '09:30:00'),
        ]);

        $this->assertSame('100.66666666', $result->rows[0]->buyAvgPrice);
    }

    public function test_cross_check_passes_when_totals_match_summary(): void
    {
        $summary = [
            new ContractSummaryLine(self::NIFTY, 'NSE', LegSide::Buy, 150, '201.00', false),
            new ContractSummaryLine(self::NIFTY, 'NSE', LegSide::Sell, 150, '210.00', false),
        ];

        // Two scalps of 75 each → 150 buy / 150 sell total, matching the summary.
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 75, '200.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '210.00', '09:30:00'),
            $this->fill(self::NIFTY, LegSide::Buy, 75, '202.00', '10:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '210.00', '10:30:00'),
        ], $summary);

        $this->assertSame([], $result->crossCheck);
    }

    public function test_cross_check_flags_quantity_mismatch(): void
    {
        $summary = [
            new ContractSummaryLine(self::NIFTY, 'NSE', LegSide::Buy, 150, '201.00', false),
            new ContractSummaryLine(self::NIFTY, 'NSE', LegSide::Sell, 150, '210.00', false),
        ];

        // Only 75/75 aggregated, but summary claims 150/150.
        $result = $this->aggregator->aggregate([
            $this->fill(self::NIFTY, LegSide::Buy, 75, '200.00', '09:00:00'),
            $this->fill(self::NIFTY, LegSide::Sell, 75, '210.00', '09:30:00'),
        ], $summary);

        $this->assertCount(1, $result->crossCheck);
        $this->assertStringContainsString('23500', $result->crossCheck[0]);
    }
}
