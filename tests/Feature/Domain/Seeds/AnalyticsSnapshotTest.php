<?php

namespace Tests\Feature\Domain\Seeds;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Analytics\Support\PeriodFactory;
use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Sets\GoldenAnalyticalSet;
use App\Domain\Strategy\Models\Strategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Locks analytics output for the golden set against a stored snapshot.
 *
 * Captures only structurally-stable fields (sample sizes, decimal-string
 * metric values, row counts) — never the volatile `dataAsOf` timestamp
 * or any field derived from `now()`. The period itself comes from
 * `DeterministicClock::default()` so the data window is reproducible.
 *
 * When seeds intentionally change, regenerate the snapshot via the
 * helper method `dumpForRegeneration()` at the bottom of this class.
 */
class AnalyticsSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private const SNAPSHOT_FIXTURE = __DIR__.'/../../../Fixtures/seeds/golden_analytics_snapshot.php';

    public function test_analytics_match_golden_snapshot(): void
    {
        app(GoldenAnalyticalSet::class)->apply();
        $actual = $this->captureSnapshot();

        if (getenv('SEED_SNAPSHOT_UPDATE') === '1') {
            $this->writeSnapshot($actual);
            $this->markTestSkipped('Snapshot regenerated. Re-run without SEED_SNAPSHOT_UPDATE to verify.');
        }

        if (! file_exists(self::SNAPSHOT_FIXTURE)) {
            $this->writeSnapshot($actual);
            $this->markTestSkipped(
                'Snapshot fixture missing; wrote initial version to '.self::SNAPSHOT_FIXTURE.
                '. Inspect, commit, then re-run.',
            );
        }

        $expected = require self::SNAPSHOT_FIXTURE;

        $this->assertSame(
            $expected,
            $actual,
            "Analytics snapshot drift. Diff (expected vs actual):\n".$this->diffSummary($expected, $actual),
        );
    }

    private function writeSnapshot(array $snapshot): void
    {
        $dir = dirname(self::SNAPSHOT_FIXTURE);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents(
            self::SNAPSHOT_FIXTURE,
            "<?php\n\nreturn ".var_export($snapshot, true).";\n",
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function captureSnapshot(): array
    {
        /** @var AnalyticsService $analytics */
        $analytics = app(AnalyticsService::class);
        /** @var PeriodFactory $periods */
        $periods = app(PeriodFactory::class);

        $clock = DeterministicClock::default();
        $period = $periods->customRange(
            $clock->daysAgo(120),
            $clock->anchor->addDay(),
            'sd1-window',
        );

        $snapshot = [];

        foreach (['carol' => 'carol@tradegenome.test', 'alice' => 'alice@tradegenome.test', 'eve' => 'eve@tradegenome.test'] as $key => $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $scope = new Scope(userId: $user->id);

            $behavior = $analytics->executionBehavior($period, $scope);
            $correlation = $analytics->signalCorrelation($period, $scope);
            $friction = $analytics->workflowFriction($period, $scope);

            $snapshot[$key] = [
                'execution_behavior' => $this->captureBehavior($behavior),
                'signal_correlation' => $this->captureCorrelation($correlation),
                'workflow_friction'  => [
                    'total_events' => $friction->totalEvents,
                    'row_count'    => count($friction->rows),
                ],
            ];

            if ($key === 'eve') {
                $strategyId = Strategy::query()->where('user_id', $user->id)->value('id');
                $eveScope = new Scope(userId: $user->id, strategyId: $strategyId);
                $evolution = $analytics->strategyEvolution($period, $eveScope);
                $snapshot[$key]['strategy_evolution'] = [
                    'sample_size' => $evolution->sampleSize,
                    'row_count'   => count($evolution->rows),
                    'rows'        => array_map(fn ($r) => [
                        'label'        => $r->label,
                        'sample_size'  => $r->sampleSize,
                    ], $evolution->rows),
                ];
            }
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function captureBehavior(\App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult $r): array
    {
        $rows = [];
        foreach ($r->rows as $row) {
            $rows[$row->key->value] = [
                'value'        => $row->value->value,
                'unit'         => $row->value->unit,
                'sample_size'  => $row->value->sampleSize,
            ];
        }
        return [
            'sample_size' => $r->sampleSize,
            'rows'        => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function captureCorrelation(\App\Domain\Analytics\DTOs\SignalCorrelationReportResult $r): array
    {
        $rows = [];
        foreach ($r->rows as $row) {
            $rows[$row->signalType->value] = [
                'matching_sample_size'    => $row->cohort->matching->sampleSize,
                'complement_sample_size'  => $row->cohort->complement->sampleSize,
                'sufficient'              => $row->sufficientSample,
            ];
        }
        return [
            'sample_size'    => $r->sampleSize,
            'min_sample_size'=> $r->minSampleSize,
            'rows'           => $rows,
        ];
    }

    private function diffSummary(array $expected, array $actual): string
    {
        return 'expected='.json_encode($expected, JSON_PRETTY_PRINT)."\nactual=".json_encode($actual, JSON_PRETTY_PRINT);
    }

    /**
     * Utility for regenerating the fixture after intentional seed changes.
     * Not a test — call manually from tinker or temporarily uncomment in
     * a test method:
     *
     *   file_put_contents(self::SNAPSHOT_FIXTURE, $this->dumpForRegeneration());
     */
    public function dumpForRegeneration(): string
    {
        return "<?php\n\nreturn ".var_export($this->captureSnapshot(), true).";\n";
    }
}
