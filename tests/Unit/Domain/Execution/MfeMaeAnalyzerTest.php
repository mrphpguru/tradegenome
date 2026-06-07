<?php

namespace Tests\Unit\Domain\Execution;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\MfeMaeAnalyzer;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\MarketData\DTOs\Candle;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class MfeMaeAnalyzerTest extends TestCase
{
    private MfeMaeAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new MfeMaeAnalyzer();
    }

    public function test_long_trade_excursion_matches_the_spec_example(): void
    {
        // Entry 100, window high 112 / low 98  →  MFE +12, MAE -2.
        $execution = $this->execution(Direction::Long, entryPrice: '100', entryQty: '30',
            plannedEntry: '100', plannedStop: '95', plannedQty: '30');

        $result = $this->analyzer->analyze($execution, $this->candles('112', '98'));

        $this->assertSame('12.00000000', $result->mfePoints);
        $this->assertSame('-2.00000000', $result->maePoints);
        $this->assertSame('12.0000', $result->mfePercent);
        $this->assertSame('-2.0000', $result->maePercent);
        // R reuses planned risk: |100-95|*30 = 150 total risk.
        $this->assertSame('2.40', $result->mfeR);   // 12*30 / 150
        $this->assertSame('-0.40', $result->maeR);   // -2*30 / 150
    }

    public function test_short_trade_excursion_matches_the_spec_example(): void
    {
        // Short entry 100, window low 88 / high 103  →  MFE +12, MAE -3.
        $execution = $this->execution(Direction::Short, entryPrice: '100', entryQty: '30',
            plannedEntry: '100', plannedStop: '105', plannedQty: '30');

        $result = $this->analyzer->analyze($execution, $this->candles('103', '88'));

        $this->assertSame('12.00000000', $result->mfePoints);
        $this->assertSame('-3.00000000', $result->maePoints);
        $this->assertSame('2.40', $result->mfeR);    // 12*30 / 150
        $this->assertSame('-0.60', $result->maeR);   // -3*30 / 150
    }

    public function test_weighted_average_entry_across_scale_in_fills(): void
    {
        // 10 @ 100 + 20 @ 130  →  weighted entry 120; high 150 → MFE 30.
        $execution = $this->execution(Direction::Long, plannedEntry: null, plannedStop: null, plannedQty: null);
        $execution->setRelation('legs', collect([
            $this->leg(LegKind::Entry, LegSide::Buy, '10', '100'),
            $this->leg(LegKind::ScaleIn, LegSide::Buy, '20', '130'),
            $this->leg(LegKind::Exit, LegSide::Sell, '30', '140'),
        ]));

        $result = $this->analyzer->analyze($execution, $this->candles('150', '118'));

        $this->assertSame('30.00000000', $result->mfePoints);  // 150 - 120
        $this->assertSame('-2.00000000', $result->maePoints);  // 118 - 120
        $this->assertNull($result->mfeR);                      // no planned risk → null R
        $this->assertNull($result->maeR);
    }

    public function test_returns_null_without_candles(): void
    {
        $execution = $this->execution(Direction::Long);

        $this->assertNull($this->analyzer->analyze($execution, []));
    }

    public function test_returns_null_without_entry_fills(): void
    {
        $execution = $this->execution(Direction::Long);
        $execution->setRelation('legs', collect([
            $this->leg(LegKind::Exit, LegSide::Sell, '30', '140'),
        ]));

        $this->assertNull($this->analyzer->analyze($execution, $this->candles('150', '90')));
    }

    /**
     * Two bars whose collective high/low are exactly $high / $low, so the
     * window extremes are unambiguous.
     *
     * @return array<int, Candle>
     */
    private function candles(string $high, string $low): array
    {
        return [
            new Candle(CarbonImmutable::parse('2026-05-29 09:20'), $low, $high, $low, $high),
            new Candle(CarbonImmutable::parse('2026-05-29 09:25'), $high, $high, $low, $low),
        ];
    }

    private function execution(
        Direction $direction,
        string $entryPrice = '100',
        string $entryQty = '30',
        ?string $plannedEntry = '100',
        ?string $plannedStop = '95',
        ?string $plannedQty = '30',
    ): StrategyExecution {
        $execution = new StrategyExecution([
            'direction'        => $direction,
            'planned_entry'    => $plannedEntry,
            'planned_stop'     => $plannedStop,
            'planned_quantity' => $plannedQty,
        ]);
        $execution->setRelation('legs', collect([
            $this->leg(LegKind::Entry, $direction === Direction::Short ? LegSide::Sell : LegSide::Buy, $entryQty, $entryPrice),
        ]));

        return $execution;
    }

    private function leg(LegKind $kind, LegSide $side, string $qty, string $price): TradeLeg
    {
        return new TradeLeg([
            'kind'     => $kind,
            'side'     => $side,
            'quantity' => $qty,
            'price'    => $price,
        ]);
    }
}
