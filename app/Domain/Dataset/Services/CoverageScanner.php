<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Services\RegimeClassifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Computes coverage for a dataset over a window (Dataset Explorer context, Phase 2).
 * **Deterministic**: a pure function of the stored rows — no `now()`, no randomness
 * (freshness/health is the registrar's concern). Completeness is measured as *density
 * within observed sessions* (actual points ÷ expected-per-observed-session), which
 * sidesteps the absence of an exchange-holiday calendar.
 *
 * May depend on MarketSession + RegimeClassifier + MarketData storage models only
 * (see docs/DATASET_DEPENDENCY_GRAPH.md).
 */
final class CoverageScanner
{
    /** Forward live-capture cadence in minutes (matches the every-5-min cron). */
    private const CAPTURE_INTERVAL_MINUTES = 5;

    public function __construct(
        private readonly MarketSession $session,
        private readonly RegimeClassifier $regimes,
    ) {}

    public function scan(DatasetId $id, ?TimeWindow $window = null): DatasetCoverage
    {
        $source = $this->captureSource($id->source);
        if ($source === null) {
            return $this->empty(); // not a capture-backed dataset (candle/quote arrive later)
        }

        $rows = $this->query($id, $source, $window)->get(['captured_at', 'exchange']);
        if ($rows->isEmpty()) {
            return $this->empty();
        }

        $timestamps = $rows->map(fn ($r) => CarbonImmutable::parse($r->captured_at))->sort()->values();
        $actual = $timestamps->count();
        $start = $timestamps->first();
        $end = $timestamps->last();

        $expectedPerSession = $this->expectedPerSession($id->source, $rows->first()->exchange);
        $byDate = $timestamps->groupBy(fn (CarbonImmutable $t) => $t->toDateString());
        $sessionCount = $byDate->count();
        $expected = $sessionCount * $expectedPerSession;

        $completeness = $expected > 0
            ? min(100.0, floor($actual / $expected * 10000) / 100) // truncate to 2dp (house style)
            : 0.0;

        return new DatasetCoverage(
            start: $start,
            end: $end,
            expectedPoints: $expected,
            actualPoints: $actual,
            completeness: $completeness,
            gaps: $this->gaps($byDate, $expectedPerSession, $id->granularity, $window),
            regimeSessions: $this->regimeSessions($id->instrument, $byDate->keys()),
        );
    }

    /** Incomplete observed sessions (day with fewer points than expected) → one TimeWindow per day. */
    private function gaps(Collection $byDate, int $expectedPerSession, $granularity, ?TimeWindow $window): array
    {
        if ($expectedPerSession <= 1) {
            return []; // EOD datasets: one point per day is complete by definition
        }

        $gaps = [];
        foreach ($byDate as $date => $points) {
            if ($points->count() < $expectedPerSession) {
                $gaps[] = new TimeWindow(
                    CarbonImmutable::parse($date.' 00:00:00'),
                    CarbonImmutable::parse($date.' 23:59:59'),
                    $granularity,
                );
            }
        }

        return $gaps;
    }

    /** @return array<string, int> regime label => session count (reuses 4D RegimeClassifier). */
    private function regimeSessions(string $instrument, Collection $dates): array
    {
        return $dates
            ->groupBy(fn (string $date) => $this->regimes->classify($instrument, $date))
            ->map->count()
            ->all();
    }

    private function query(DatasetId $id, string $source, ?TimeWindow $window)
    {
        $query = OptionChainCapture::query()
            ->where('underlying', $id->instrument)
            ->where('source', $source);

        if ($id->kind === DatasetKind::Future) {
            $query->whereNotNull('future_ref');
        }

        if ($window !== null) {
            $query->whereBetween('captured_at', [$window->from, $window->to]);
        }

        return $query;
    }

    private function expectedPerSession(DataSource $source, ?string $exchange): int
    {
        if ($source === DataSource::Bhavcopy) {
            return 1; // EOD bhavcopy: one snapshot per session
        }

        $minutes = $this->session->sessionMinutes($this->sessionKey($exchange));

        return $minutes === null ? 1 : (int) ceil($minutes / self::CAPTURE_INTERVAL_MINUTES);
    }

    private function sessionKey(?string $exchange): string
    {
        return match ($exchange) {
            'mcx_fo'           => 'mcx',
            'nse_fo', 'bse_fo' => 'nse',
            default            => 'unknown',
        };
    }

    private function captureSource(DataSource $source): ?string
    {
        return match ($source) {
            DataSource::KotakLive => 'kotak',
            DataSource::Bhavcopy  => 'bhavcopy',
            DataSource::Seed      => 'seed',
            default               => null,
        };
    }

    private function empty(): DatasetCoverage
    {
        return new DatasetCoverage(null, null, 0, 0, 0.0);
    }
}
