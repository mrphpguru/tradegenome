<?php

namespace App\Domain\Dataset\Services;

use Illuminate\Support\Facades\DB;

use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetDescriptor;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Health;
use App\Domain\Dataset\Enums\Segment;
use App\Domain\Dataset\Models\Dataset;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Upserts a catalog row from a coverage scan (Dataset Explorer context, Phase 2).
 * The **only** writer of `datasets` rows — they are derived artifacts, never
 * hand-edited; storage stays the source of truth. Idempotent per DatasetId.
 * Health (the one clock-dependent value) is computed here, not in the scanner, so the
 * scanner stays deterministic.
 */
final class DatasetRegistrar
{
    /** Beyond this age the latest point is "stale" (live = 1 day, bhavcopy EOD = 4 days). */
    private const STALE_AFTER_HOURS_LIVE = 24;

    private const STALE_AFTER_HOURS_EOD = 96;

    public function __construct(private readonly CoverageScanner $scanner) {}

    public function register(DatasetId $id, ?CarbonImmutable $now = null): DatasetDescriptor
    {
        $now ??= CarbonImmutable::now();
        $coverage = $this->scanner->scan($id);
        $segment = $this->segmentFor($id);
        $health = $this->health($coverage, $id->source, $now);

        Dataset::updateOrCreate(
            [
                'kind' => $id->kind->value,
                'instrument' => $id->instrument,
                'source' => $id->source->value,
                'granularity' => $id->granularity->value,
            ],
            [
                'segment' => $segment?->value,
                'coverage_start' => $coverage->start,
                'coverage_end' => $coverage->end,
                'point_count' => $coverage->actualPoints,
                'expected_points' => $coverage->expectedPoints,
                'completeness' => $coverage->completeness,
                'gap_count' => count($coverage->gaps),
                'health' => $health->value,
                'storage_ref' => 'option_chain_captures',
                'schema_version' => 1,
                'metadata_json' => [
                    'gaps' => array_map(
                        fn ($w) => ['from' => $w->from->toIso8601String(), 'to' => $w->to->toIso8601String()],
                        $coverage->gaps,
                    ),
                    'regime_sessions' => $coverage->regimeSessions,
                ],
                'last_refreshed_at' => $now,
            ],
        );

        return new DatasetDescriptor(
            id: $id,
            segment: $segment ?? Segment::NseFo,
            coverage: $coverage,
            pointCount: $coverage->actualPoints,
            lastRefreshedAt: $now,
            health: $health,
        );
    }

    private function health(DatasetCoverage $coverage, DataSource $source, CarbonImmutable $now): Health
    {
        if ($coverage->actualPoints === 0 || $coverage->end === null) {
            return Health::Empty;
        }

        $staleAfter = $source === DataSource::Bhavcopy ? self::STALE_AFTER_HOURS_EOD : self::STALE_AFTER_HOURS_LIVE;
        if (abs($coverage->end->diffInHours($now)) > $staleAfter) {
            return Health::Stale;
        }

        return $coverage->gaps !== [] ? Health::Partial : Health::Fresh;
    }

    private function segmentFor(DatasetId $id): ?Segment
    {
        if ($id->kind === DatasetKind::Candle) {
            $segment = DB::table('instruments')
                ->join('underlyings', 'underlyings.id', '=', 'instruments.underlying_id')
                ->join('exchange_segments', 'exchange_segments.id', '=', 'instruments.exchange_segment_id')
                ->where('underlyings.symbol', strtoupper($id->instrument))
                ->value('exchange_segments.code');

            return $segment ? Segment::tryFrom(strtolower((string) $segment)) : null;
        }

        $source = match ($id->source) {
            DataSource::KotakLive => 'kotak',
            DataSource::Bhavcopy  => 'bhavcopy',
            DataSource::Seed      => 'seed',
            default               => null,
        };

        if ($source === null) {
            return null;
        }

        $exchange = OptionChainCapture::query()
            ->where('underlying', $id->instrument)->where('source', $source)
            ->value('exchange');

        return $exchange === null ? null : Segment::tryFrom($exchange);
    }
}
