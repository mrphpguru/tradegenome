<?php

namespace Tests\Unit\Domain\Execution\Metrics;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\Services\LegMatchingEngine;
use DomainException;
use PHPUnit\Framework\TestCase;

class LegMatchingEngineZeroLegTest extends TestCase
{
    private function leg(LegKind $kind, LegSide $side, string $quantity, string $price, int $id): object
    {
        return (object) compact('kind', 'side', 'quantity', 'price', 'id');
    }

    public function test_a_zero_quantity_leg_is_skipped_rather_than_failing_the_match(): void
    {
        // Mirrors the real bad row: an entry plus a zero-size exit fill.
        $legs = [
            $this->leg(LegKind::Entry, LegSide::Buy, '1250', '0.85', 1),
            $this->leg(LegKind::Exit, LegSide::Sell, '0', '0', 2),
        ];

        $result = (new LegMatchingEngine())->match($legs, Direction::Long);

        $this->assertSame('1250.00000000', $result['open_quantity']);
        $this->assertSame('0.00000000', $result['closed_quantity']);
        $this->assertSame([], $result['realizations']);
    }

    public function test_a_zero_leg_does_not_block_a_later_real_close(): void
    {
        $legs = [
            $this->leg(LegKind::Entry, LegSide::Buy, '10', '100', 1),
            $this->leg(LegKind::Exit, LegSide::Sell, '0', '0', 2),    // skipped
            $this->leg(LegKind::Exit, LegSide::Sell, '10', '110', 3), // closes the lot
        ];

        $result = (new LegMatchingEngine())->match($legs, Direction::Long);

        $this->assertSame('10.00000000', $result['closed_quantity']);
        $this->assertCount(1, $result['realizations']);
        $this->assertSame('100.00000000', $result['realizations'][0]->grossPnl);
    }

    public function test_a_negative_quantity_still_throws(): void
    {
        $this->expectException(DomainException::class);

        (new LegMatchingEngine())->match(
            [$this->leg(LegKind::Entry, LegSide::Buy, '-5', '100', 1)],
            Direction::Long,
        );
    }
}
