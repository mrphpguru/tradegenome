<?php

namespace Tests\Unit\Domain\Evidence;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\DefendersObservation;
use App\Domain\Analyst\Evidence\Observations\DistanceObservation;
use App\Domain\Analyst\Evidence\Observations\PremiumObservation;
use App\Domain\Analyst\Evidence\Observations\StructureObservation;
use App\Domain\Analyst\Evidence\Observations\TimeObservation;
use App\Domain\Analyst\Evidence\Observations\TodaysBehaviourObservation;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The vocabulary law, enforced. If a statement cannot be written without these words, the domain
 * does not know the thing it is trying to say and must be silent instead.
 *
 * Do not weaken this list to make a phrasing pass — change the phrasing.
 */
class EvidenceVocabularyTest extends TestCase
{
    private const FORBIDDEN = [
        'safe', 'risky', 'likely', 'unlikely', 'probability', 'odds', 'edge', 'magnet', 'target',
        'will hold', 'will cap', 'road closed', 'exhausted', 'coiling', 'about to', 'setting up',
        'should', 'because', 'causes', 'tend', 'habit', 'aggressive', 'disciplined', 'strong wall',
        'solid', 'cheap', 'rich', 'expensive', 'recommend', 'suggest', 'opportunity',
    ];

    /** Every statement each observation can produce, across known / partial / unknown. */
    public static function statements(): array
    {
        $p = new Provenance(CarbonImmutable::parse('2026-07-21 09:00:00'), null, null, DataCompleteness::full(5), 'test');

        $observations = [
            new DistanceObservation(ObservationState::Known, $p, points: 181, todayRange: 129, ratio: 1.4),
            new DistanceObservation(ObservationState::Partial, $p, points: 181),
            new DistanceObservation(ObservationState::Unknown, $p, unknownReason: 'no spot reference captured'),
            new TimeObservation(ObservationState::Known, $p, minutesRemaining: 48, windowLow: 40, windowHigh: 210, sessions: 12),
            new TimeObservation(ObservationState::Partial, $p, minutesRemaining: 48, sessions: 2),
            new TimeObservation(ObservationState::Unknown, $p),
            new StructureObservation(ObservationState::Known, $p, walls: [
                ['strike' => 24700.0, 'oi' => 900, 'isHeaviest' => true],
                ['strike' => 24750.0, 'oi' => 400, 'isHeaviest' => false],
            ], side: 'call'),
            new StructureObservation(ObservationState::Known, $p, walls: [], side: 'call'),
            new StructureObservation(ObservationState::Unknown, $p),
            new DefendersObservation(ObservationState::Known, $p, strike: 24700, changePct: 18.2, oiNow: 900, direction: 'adding', sinceLabel: '1:45'),
            new DefendersObservation(ObservationState::Known, $p, strike: 24700, changePct: -12.0, oiNow: 700, direction: 'reducing', sinceLabel: '1:45'),
            new DefendersObservation(ObservationState::Partial, $p, strike: 24700, oiNow: 900, direction: 'unclear'),
            new DefendersObservation(ObservationState::Unknown, $p),
            new PremiumObservation(ObservationState::Known, $p, now: 7.0, then: 12.0, sinceLabel: '2:30'),
            new PremiumObservation(ObservationState::Partial, $p, now: 7.0),
            new PremiumObservation(ObservationState::Unknown, $p),
            new TodaysBehaviourObservation(ObservationState::Known, $p, breaks: 0, wallChanges: 0),
            new TodaysBehaviourObservation(ObservationState::Known, $p, breaks: 2, wallChanges: 3),
            new TodaysBehaviourObservation(ObservationState::Unknown, $p),
        ];

        return array_map(fn ($o) => [$o->kind()->value, $o->statement()], $observations);
    }

    #[DataProvider('statements')]
    public function test_no_statement_forecasts_recommends_or_judges(string $kind, string $statement): void
    {
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $statement,
                "[{$kind}] statement contains forbidden vocabulary '{$word}': {$statement}"
            );
        }
    }

    /** The card's labels are presentation; they must stay plain-language, not internal jargon. */
    public function test_card_labels_are_plain_language(): void
    {
        $labels = array_map(fn (ObservationKind $k) => $k->label(), ObservationKind::cardOrder());

        $this->assertSame(
            ['Distance', 'Time', 'Structure', 'Defenders', 'Premium', "Today's Behaviour"],
            $labels,
        );
    }
}
