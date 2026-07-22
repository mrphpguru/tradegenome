<?php

namespace Tests\Unit\Domain\Evidence;

use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\DistanceObservation;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\PremiumObservation;
use App\Domain\Analyst\Evidence\Observations\TimeObservation;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class EvidenceObservationTest extends TestCase
{
    private function provenance(): Provenance
    {
        return new Provenance(CarbonImmutable::parse('2026-07-21 09:00:00'), null, null, DataCompleteness::full(10), 'test');
    }

    public function test_distance_states_its_comparison_not_a_bare_number(): void
    {
        $observation = new DistanceObservation(ObservationState::Known, $this->provenance(), points: 181, todayRange: 129.3, ratio: 1.4);

        $this->assertSame('181 pts away — 1.4× everything this market has moved today', $observation->statement());
    }

    public function test_unknown_is_stated_with_its_reason_never_left_blank(): void
    {
        $observation = new DistanceObservation(ObservationState::Unknown, $this->provenance(), unknownReason: 'no spot reference captured');

        $this->assertStringStartsWith('Not known —', $observation->statement());
        $this->assertStringContainsString('no spot reference captured', $observation->statement());
    }

    public function test_insufficient_history_is_declared_with_its_sample_size(): void
    {
        $observation = new TimeObservation(ObservationState::Partial, $this->provenance(), minutesRemaining: 48, sessions: 2);

        $this->assertStringContainsString('n=2, need 5', $observation->statement());
    }

    /** The signature is the MEANING, not the number — small moves inside a band must not register. */
    public function test_signature_is_coarse_so_small_moves_are_not_material(): void
    {
        $a = new DistanceObservation(ObservationState::Known, $this->provenance(), points: 181, todayRange: 129, ratio: 1.40);
        $b = new DistanceObservation(ObservationState::Known, $this->provenance(), points: 186, todayRange: 129, ratio: 1.44);

        $this->assertTrue($a->signature()->equals($b->signature()));
    }

    public function test_signature_changes_when_the_line_would_genuinely_read_differently(): void
    {
        $a = new DistanceObservation(ObservationState::Known, $this->provenance(), points: 181, todayRange: 129, ratio: 1.4);
        $b = new DistanceObservation(ObservationState::Known, $this->provenance(), points: 340, todayRange: 129, ratio: 2.6);

        $this->assertFalse($a->signature()->equals($b->signature()));
    }

    /** Known → Unknown is material: his reading is now thinner than he believes. */
    public function test_going_unknown_is_a_material_change(): void
    {
        $known = new PremiumObservation(ObservationState::Known, $this->provenance(), now: 7.0, then: 12.0);
        $unknown = new PremiumObservation(ObservationState::Unknown, $this->provenance(), unknownReason: 'capture gap');

        $this->assertFalse($known->signature()->equals($unknown->signature()));
    }

    /**
     * Signatures must be pure over their own facts, so a stored observation can be re-signed under
     * a new signatureVersion without recompiling from market data (EVIDENCE_PLATFORM.md §9).
     */
    public function test_an_observation_round_trips_through_storage_and_re_signs_itself(): void
    {
        $original = new PremiumObservation(ObservationState::Known, $this->provenance(), now: 7.0, then: 12.0, sinceLabel: '2:30');

        $restored = EvidenceObservation::restore($original->toArray());

        $this->assertSame($original->statement(), $restored->statement());
        $this->assertTrue($original->signature()->equals($restored->signature()));
    }
}
