<?php

namespace Tests\Unit\Domain\Evidence;

use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\DTOs\ReReadInvitation;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\DistanceObservation;
use App\Domain\Analyst\Evidence\Observations\PremiumObservation;
use App\Domain\Analyst\Evidence\Observations\TimeObservation;
use App\Domain\Analyst\Evidence\Services\EvidenceComparator;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Comparison operates on SNAPSHOTS, never on raw market events, and materiality comes from reading
 * signatures rather than from any threshold on a field.
 */
class EvidenceComparatorTest extends TestCase
{
    private function snapshot(array $observations, string $asOf = '2026-07-21 14:42'): EvidenceSnapshot
    {
        $keyed = [];
        foreach ($observations as $o) {
            $keyed[$o->kind()->value] = $o;
        }

        return new EvidenceSnapshot(
            EvidenceSubject::make('NIFTY', '2026-07-21', 24800, 'CE'),
            CarbonImmutable::parse($asOf, 'Asia/Kolkata'),
            $keyed,
            DataCompleteness::full(300),
            'v1',
            'v1',
        );
    }

    private function provenance(): Provenance
    {
        return new Provenance(CarbonImmutable::parse('2026-07-21 14:42'), null, null, DataCompleteness::full(5), 'test');
    }

    public function test_an_unchanged_reading_is_not_material(): void
    {
        $before = $this->snapshot([new DistanceObservation(ObservationState::Known, $this->provenance(), points: 181, todayRange: 129, ratio: 1.4)]);
        $after = $this->snapshot([new DistanceObservation(ObservationState::Known, $this->provenance(), points: 186, todayRange: 129, ratio: 1.44)]);

        $this->assertFalse((new EvidenceComparator)->compare($before, $after)->isMaterial());
    }

    public function test_a_line_that_would_read_differently_is_material(): void
    {
        $before = $this->snapshot([new PremiumObservation(ObservationState::Known, $this->provenance(), now: 12.0, then: 12.0)]);
        $after = $this->snapshot([new PremiumObservation(ObservationState::Known, $this->provenance(), now: 4.0, then: 12.0)]);

        $delta = (new EvidenceComparator)->compare($before, $after);

        $this->assertTrue($delta->isMaterial());
        $this->assertSame([ObservationKind::Premium], $delta->changed);
    }

    /**
     * A reading can go stale with nothing in the chain having moved — for an expiry seller, thirty
     * drained minutes genuinely change the picture.
     */
    public function test_time_alone_can_make_a_reading_stale(): void
    {
        $before = $this->snapshot([new TimeObservation(ObservationState::Known, $this->provenance(), minutesRemaining: 48, windowLow: 40, windowHigh: 210, sessions: 12)]);
        $after = $this->snapshot([new TimeObservation(ObservationState::Known, $this->provenance(), minutesRemaining: 20, windowLow: 40, windowHigh: 210, sessions: 12)]);

        $this->assertTrue((new EvidenceComparator)->compare($before, $after)->isMaterial());
    }

    public function test_a_capture_gap_invites_a_re_read(): void
    {
        $before = $this->snapshot([new PremiumObservation(ObservationState::Known, $this->provenance(), now: 7.0, then: 12.0)]);
        $after = $this->snapshot([new PremiumObservation(ObservationState::Unknown, $this->provenance(), unknownReason: 'capture gap 2:31–2:38')]);

        $this->assertTrue((new EvidenceComparator)->compare($before, $after)->isMaterial());
    }

    public function test_snapshots_of_different_subjects_are_never_compared(): void
    {
        $before = $this->snapshot([new PremiumObservation(ObservationState::Known, $this->provenance(), now: 12.0)]);

        $other = new EvidenceSnapshot(
            EvidenceSubject::make('NIFTY', '2026-07-21', 24900, 'CE'),
            CarbonImmutable::parse('2026-07-21 14:42'),
            [],
            DataCompleteness::full(5),
            'v1',
            'v1',
        );

        $this->assertFalse((new EvidenceComparator)->compare($before, $other)->isMaterial());
    }

    /**
     * The product law, enforced structurally: an invitation states the staleness and never the
     * change. If someone adds a delta/reason field here, this fails — which is the point.
     */
    public function test_an_invitation_cannot_carry_the_reason(): void
    {
        $properties = array_map(
            fn ($p) => $p->getName(),
            (new ReflectionClass(ReReadInvitation::class))->getProperties(),
        );

        sort($properties);

        $this->assertSame(['readAt', 'subject'], $properties);
    }
}
