<?php

namespace Tests\Unit\Domain\Evidence;

use App\Domain\Analyst\Evidence\Builders\DefendersObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\DistanceObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\PremiumObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\StructureObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\TimeObservationBuilder;
use App\Domain\Analyst\Evidence\Builders\TodaysBehaviourObservationBuilder;
use App\Domain\Analyst\Evidence\Card\EvidenceCardComposer;
use App\Domain\Analyst\Evidence\Contracts\EvidenceWarehouse;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Services\EvidenceCompiler;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use App\Domain\Analyst\Evidence\ValueObjects\SessionWindow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The compiler is exercised against a hand-built context with no database at all — which is itself
 * the proof that builders are pure and never reach for the warehouse or a clock.
 */
class EvidenceCompilerTest extends TestCase
{
    private function subject(): EvidenceSubject
    {
        return EvidenceSubject::make('NIFTY', '2026-07-21', 24800, 'CE');
    }

    private function context(float $spot = 24619, array $overrides = []): EvidenceContext
    {
        $at = fn (string $t) => CarbonImmutable::parse("2026-07-21 {$t}", 'Asia/Kolkata');

        $strikes = $overrides['strikesNow'] ?? [
            '24700' => ['ce_oi' => 900000, 'ce_ltp' => 42.0, 'pe_oi' => 100, 'pe_ltp' => 3.0],
            '24750' => ['ce_oi' => 400000, 'ce_ltp' => 22.0, 'pe_oi' => 100, 'pe_ltp' => 2.0],
            '24800' => ['ce_oi' => 300000, 'ce_ltp' => 7.0, 'pe_oi' => 100, 'pe_ltp' => 1.0],
        ];

        $then = $overrides['strikesThen'] ?? [
            '24700' => ['ce_oi' => 762000, 'ce_ltp' => 60.0, 'pe_oi' => 100, 'pe_ltp' => 3.0],
            '24750' => ['ce_oi' => 380000, 'ce_ltp' => 30.0, 'pe_oi' => 100, 'pe_ltp' => 2.0],
            '24800' => ['ce_oi' => 290000, 'ce_ltp' => 12.0, 'pe_oi' => 100, 'pe_ltp' => 1.0],
        ];

        $window = new SessionWindow(
            spotSeries: [
                ['at' => $at('09:20'), 'spot' => 24560.0],
                ['at' => $at('12:00'), 'spot' => 24690.0],
                ['at' => $at('14:42'), 'spot' => $spot],
            ],
            strikesNow: $strikes,
            strikesThen: $then,
            wallHistory: [
                ['at' => $at('09:20'), 'call' => 24700.0, 'put' => 24500.0, 'spot' => 24560.0],
                ['at' => $at('12:00'), 'call' => 24700.0, 'put' => 24500.0, 'spot' => 24690.0],
                ['at' => $at('14:42'), 'call' => 24700.0, 'put' => 24500.0, 'spot' => $spot],
            ],
            referenceAt: $at('13:45'),
            sessionClose: $at('15:30'),
            completeness: DataCompleteness::full(320),
        );

        return new EvidenceContext($this->subject(), $at('14:42'), $window, $overrides['priorTravel'] ?? [40.0, 210.0, 88.0, 120.0, 95.0, 150.0]);
    }

    private function compiler(EvidenceContext $context): EvidenceCompiler
    {
        $warehouse = new class($context) implements EvidenceWarehouse
        {
            public function __construct(private EvidenceContext $context) {}

            public function contextFor(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceContext
            {
                return $this->context;
            }
        };

        // Registered deliberately out of card order — the compiler must not care.
        return new EvidenceCompiler($warehouse, [
            new PremiumObservationBuilder,
            new TodaysBehaviourObservationBuilder,
            new DistanceObservationBuilder,
            new DefendersObservationBuilder,
            new TimeObservationBuilder,
            new StructureObservationBuilder,
        ]);
    }

    public function test_it_compiles_all_six_observations_in_card_order(): void
    {
        $snapshot = $this->compiler($this->context())->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));

        $this->assertSame(
            array_map(fn (ObservationKind $k) => $k->value, ObservationKind::cardOrder()),
            array_keys($snapshot->observations),
        );
    }

    public function test_distance_is_measured_against_todays_range(): void
    {
        $snapshot = $this->compiler($this->context())->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));

        $distance = $snapshot->observation(ObservationKind::Distance);

        $this->assertSame(181.0, $distance->points);
        $this->assertSame(130.0, $distance->todayRange);          // 24690 − 24560
        $this->assertStringContainsString('1.4×', $distance->statement());
    }

    public function test_structure_reports_only_the_walls_between_spot_and_the_strike(): void
    {
        $snapshot = $this->compiler($this->context())->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));

        $structure = $snapshot->observation(ObservationKind::Structure);

        // 24700 and 24750 — the candidate strike itself is what he is selling, not an obstacle.
        $this->assertCount(2, $structure->walls);
        $this->assertSame(24700.0, $structure->walls[0]['strike']); // nearest to spot first
        $this->assertTrue($structure->walls[0]['isHeaviest']);
        $this->assertSame('2 call walls between spot and strike: 24,700 (heaviest on the board), 24,750', $structure->statement());
    }

    public function test_defenders_reports_direction_at_the_nearest_wall(): void
    {
        $snapshot = $this->compiler($this->context())->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));

        $defenders = $snapshot->observation(ObservationKind::Defenders);

        $this->assertSame('adding', $defenders->direction);
        $this->assertSame(24700.0, $defenders->strike);
        $this->assertStringContainsString('still being added to', $defenders->statement());
    }

    public function test_premium_states_the_markets_own_price_for_the_chosen_strike(): void
    {
        $snapshot = $this->compiler($this->context())->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));

        $this->assertSame('₹12.00 → ₹7.00 since 1:45', $snapshot->observation(ObservationKind::Premium)->statement());
    }

    /** A kind that cannot be filled still occupies its line, stated — never silently dropped. */
    public function test_every_line_renders_even_when_the_evidence_is_missing(): void
    {
        $context = new EvidenceContext($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'), SessionWindow::empty(), []);

        $snapshot = $this->compiler($context)->for($this->subject(), CarbonImmutable::parse('2026-07-21 14:42', 'Asia/Kolkata'));
        $lines = (new EvidenceCardComposer)->compose($snapshot);

        $this->assertCount(6, $lines);
        foreach ($lines as $line) {
            $this->assertNotSame('', $line->statement());
            $this->assertSame(ObservationState::Unknown, $line->observation->state);
            $this->assertStringStartsWith('Not known —', $line->statement());
        }
    }
}
