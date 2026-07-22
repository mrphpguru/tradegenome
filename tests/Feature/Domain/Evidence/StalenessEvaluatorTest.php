<?php

namespace Tests\Feature\Domain\Evidence;

use App\Domain\Analyst\Evidence\Contracts\EvidenceQuery;
use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\PremiumObservation;
use App\Domain\Analyst\Evidence\Repositories\EloquentEvidenceReadLog;
use App\Domain\Analyst\Evidence\Services\EvidenceComparator;
use App\Domain\Analyst\Evidence\Services\StalenessEvaluator;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The invitation emerges from comparing snapshots — never from a scanner, a scheduler, or an event
 * trigger. Repeats are structurally impossible rather than filtered.
 */
class StalenessEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private EvidenceSubject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = EvidenceSubject::make('NIFTY', '2026-07-21', 24800, 'CE');
    }

    private function snapshot(float $premium, string $asOf = '2026-07-21 14:42'): EvidenceSnapshot
    {
        $provenance = new Provenance(CarbonImmutable::parse($asOf), null, null, DataCompleteness::full(5), 'test');
        $observation = new PremiumObservation(ObservationState::Known, $provenance, now: $premium, then: 12.0);

        return new EvidenceSnapshot(
            $this->subject,
            CarbonImmutable::parse($asOf),
            [$observation->kind()->value => $observation],
            DataCompleteness::full(5),
            'v1',
            'v1',
        );
    }

    private function evaluator(EvidenceSnapshot $current): StalenessEvaluator
    {
        $query = new class($current) implements EvidenceQuery
        {
            public function __construct(private EvidenceSnapshot $snapshot) {}

            public function for(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceSnapshot
            {
                return $this->snapshot;
            }
        };

        return new StalenessEvaluator(new EloquentEvidenceReadLog, $query, new EvidenceComparator);
    }

    public function test_no_invitation_when_the_reading_still_reads_the_same(): void
    {
        $user = User::factory()->create();
        (new EloquentEvidenceReadLog)->record($user->id, $this->snapshot(12.0), CarbonImmutable::parse('2026-07-21 14:42'));

        $invitation = $this->evaluator($this->snapshot(11.5))->invitationFor($user->id, CarbonImmutable::parse('2026-07-21 14:50'));

        $this->assertNull($invitation);
    }

    public function test_it_invites_a_re_read_when_the_reading_would_read_differently(): void
    {
        $user = User::factory()->create();
        (new EloquentEvidenceReadLog)->record($user->id, $this->snapshot(12.0), CarbonImmutable::parse('2026-07-21 14:12', 'Asia/Kolkata'));

        $invitation = $this->evaluator($this->snapshot(3.0))->invitationFor($user->id, CarbonImmutable::parse('2026-07-21 14:50', 'Asia/Kolkata'));

        $this->assertNotNull($invitation);
        $this->assertTrue($invitation->subject->equals($this->subject));
        // The invitation states when HE read it, in his own clock — the staleness, never the change.
        $this->assertSame('2:12', $invitation->readAt->setTimezone('Asia/Kolkata')->format('g:i'));
    }

    /** Re-reading moves the baseline, so the invitation is extinguished rather than de-duplicated. */
    public function test_re_reading_extinguishes_the_invitation(): void
    {
        $user = User::factory()->create();
        $log = new EloquentEvidenceReadLog;

        $log->record($user->id, $this->snapshot(12.0), CarbonImmutable::parse('2026-07-21 14:12'));
        $this->assertNotNull($this->evaluator($this->snapshot(3.0))->invitationFor($user->id, CarbonImmutable::parse('2026-07-21 14:50')));

        $log->record($user->id, $this->snapshot(3.0), CarbonImmutable::parse('2026-07-21 14:51'));

        $this->assertNull($this->evaluator($this->snapshot(3.0))->invitationFor($user->id, CarbonImmutable::parse('2026-07-21 14:52')));
    }

    public function test_readings_are_scoped_to_the_user_who_took_them(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        (new EloquentEvidenceReadLog)->record($theirs->id, $this->snapshot(12.0), CarbonImmutable::parse('2026-07-21 14:12'));

        $this->assertNull($this->evaluator($this->snapshot(3.0))->invitationFor($mine->id, CarbonImmutable::parse('2026-07-21 14:50')));
    }

    /** A stored reading survives the round trip verbatim — it is the receipt of what he was shown. */
    public function test_a_stored_reading_round_trips_with_its_statements_intact(): void
    {
        $user = User::factory()->create();
        $log = new EloquentEvidenceReadLog;

        $log->record($user->id, $this->snapshot(7.0), CarbonImmutable::parse('2026-07-21 14:42'));

        $read = $log->latestFor($user->id, $this->subject);

        $this->assertNotNull($read);
        $this->assertSame('₹12.00 → ₹7.00', $read->snapshot->observation(ObservationKind::Premium)->statement());
    }
}
