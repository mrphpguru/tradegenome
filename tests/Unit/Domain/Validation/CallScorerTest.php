<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Services\CallScorer;
use App\Domain\Validation\Services\CandleRegimeClassifier;
use App\Domain\Validation\ValueObjects\CallSpec;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CallScorerTest extends TestCase
{
    private function scorer(): CallScorer
    {
        return new CallScorer(new CandleRegimeClassifier);
    }

    private function callSpec(Direction $direction): CallSpec
    {
        return new CallSpec('NIFTY', $direction, CarbonImmutable::parse('2026-06-10 09:30'), '1d');
    }

    /** @param array<int, array{float,float,float,float}> $ohlc */
    private function bars(array $ohlc): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 00:00:00');

        return array_map(function ($r) use (&$ts) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3]);
            $ts = $ts->addDay();

            return $bar;
        }, $ohlc);
    }

    public function test_bull_call_that_rises_is_correct_with_direction_aware_excursions(): void
    {
        // priceAt = 100 (first open); close 103 → +3%. high 104 (+4 MFE), low 99 (-1 MAE).
        $outcome = $this->scorer()->score($this->callSpec(Direction::Bull), $this->bars([
            [100, 101, 99, 100.5],
            [100.5, 104, 100, 103],
        ]));

        $this->assertSame(Outcome::Correct, $outcome->outcome);
        $this->assertSame(100.0, $outcome->priceAt);
        $this->assertSame(3.0, $outcome->retClose);
        $this->assertSame(4.0, $outcome->mfe);   // best favorable move
        $this->assertSame(-1.0, $outcome->mae);  // worst adverse move
        $this->assertSame(2, $outcome->holdingBars);
    }

    public function test_bull_call_that_falls_is_incorrect(): void
    {
        $outcome = $this->scorer()->score($this->callSpec(Direction::Bull), $this->bars([
            [100, 100, 96, 97],
        ]));

        $this->assertSame(Outcome::Incorrect, $outcome->outcome);
    }

    public function test_bear_call_that_falls_is_correct(): void
    {
        // bear: price drops to 97 → Correct; MFE is the favorable (down) move.
        $outcome = $this->scorer()->score($this->callSpec(Direction::Bear), $this->bars([
            [100, 101, 96, 97],
        ]));

        $this->assertSame(Outcome::Correct, $outcome->outcome);
        $this->assertSame(4.0, $outcome->mfe);   // -ret(low 96) = +4
        $this->assertSame(-1.0, $outcome->mae);  // -ret(high 101) = -1
    }

    public function test_move_inside_the_deadband_is_flat(): void
    {
        $outcome = $this->scorer()->score($this->callSpec(Direction::Bull), $this->bars([
            [100, 100.05, 99.97, 100.05], // +0.05% < 0.1% deadband
        ]));

        $this->assertSame(Outcome::Flat, $outcome->outcome);
    }

    public function test_no_forward_data_is_pending(): void
    {
        $outcome = $this->scorer()->score($this->callSpec(Direction::Bull), []);

        $this->assertSame(Outcome::Pending, $outcome->outcome);
        $this->assertNull($outcome->retClose);
    }
}
