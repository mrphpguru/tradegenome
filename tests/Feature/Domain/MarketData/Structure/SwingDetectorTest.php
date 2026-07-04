<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detectors\SwingDetector;
use App\Domain\MarketData\Structure\Enums\SwingKind;
use App\Domain\MarketData\Structure\Enums\SwingScope;
use Tests\TestCase;

class SwingDetectorTest extends TestCase
{
    /**
     * @param  list<float>  $highs
     * @param  list<float>  $lows
     * @return list<array{ts: string, high: float, low: float}>
     */
    private function bars(array $highs, array $lows): array
    {
        $bars = [];
        foreach ($highs as $i => $h) {
            $bars[] = ['ts' => (string) $i, 'high' => (float) $h, 'low' => (float) $lows[$i]];
        }

        return $bars;
    }

    public function test_detects_a_swing_high_with_confirmation_index(): void
    {
        // Single clean peak at index 3; lows monotonic so there is no interior trough.
        $bars = $this->bars(
            highs: [10, 11, 12, 15, 12, 11, 10],
            lows: [9, 8, 7, 6, 5, 4, 3],
        );

        $swings = (new SwingDetector)->detect($bars, internalStrength: 2, externalStrength: 4);

        $this->assertCount(1, $swings);
        $s = $swings[0];
        $this->assertSame(SwingKind::High, $s->kind);
        $this->assertSame(3, $s->barIndex);
        $this->assertSame(15.0, $s->price);
        $this->assertSame(SwingScope::Internal, $s->scope);   // external (±4) can't be confirmed in 7 bars
        $this->assertSame(2, $s->strength);
        $this->assertSame(5, $s->confirmedAtIndex);            // i + strength
    }

    public function test_a_plateau_of_equal_highs_is_not_a_pivot(): void
    {
        // Twin top (13, 13) — strictness means neither bar is a pivot.
        $bars = $this->bars(
            highs: [10, 11, 13, 13, 11, 10],
            lows: [9, 8, 7, 6, 5, 4],
        );

        $highs = array_filter(
            (new SwingDetector)->detect($bars, internalStrength: 1, externalStrength: 2),
            fn ($s) => $s->kind === SwingKind::High,
        );

        $this->assertSame([], array_values($highs));
    }

    public function test_classifies_internal_and_external_swings(): void
    {
        // Minor peaks (2) every other bar, one major peak (10) at index 5. Flat lows → no troughs.
        $bars = $this->bars(
            highs: [1, 2, 1, 2, 1, 10, 1, 2, 1, 2, 1],
            lows: array_fill(0, 11, 0),
        );

        $swings = (new SwingDetector)->detect($bars, internalStrength: 1, externalStrength: 3);
        $byIndex = [];
        foreach ($swings as $s) {
            $byIndex[$s->barIndex] = $s;
        }

        // The major peak clears the external strength; the minor peaks are internal.
        $this->assertSame(SwingScope::External, $byIndex[5]->scope);
        $this->assertSame(3, $byIndex[5]->strength);
        $this->assertSame(8, $byIndex[5]->confirmedAtIndex);
        $this->assertSame(SwingScope::Internal, $byIndex[1]->scope);
        $this->assertSame(SwingScope::Internal, $byIndex[3]->scope);
    }

    public function test_no_look_ahead_unconfirmed_pivot_near_the_edge_is_not_emitted(): void
    {
        // A peak at index 3 with only one bar to its right cannot be confirmed at strength 2.
        $bars = $this->bars(
            highs: [1, 1, 1, 5, 1],
            lows: array_fill(0, 5, 0),
        );

        $swings = (new SwingDetector)->detect($bars, internalStrength: 2, externalStrength: 3);

        $this->assertSame([], $swings);
    }

    public function test_detects_a_swing_low(): void
    {
        // Mirror case: a clean trough at index 3, highs monotonic so there is no interior peak.
        $bars = $this->bars(
            highs: [1, 2, 3, 4, 5, 6, 7],
            lows: [10, 9, 8, 5, 8, 9, 10],
        );

        $swings = (new SwingDetector)->detect($bars, internalStrength: 2, externalStrength: 4);

        $this->assertCount(1, $swings);
        $this->assertSame(SwingKind::Low, $swings[0]->kind);
        $this->assertSame(3, $swings[0]->barIndex);
        $this->assertSame(5.0, $swings[0]->price);
    }
}
