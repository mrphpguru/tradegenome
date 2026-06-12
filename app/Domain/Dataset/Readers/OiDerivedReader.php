<?php

namespace App\Domain\Dataset\Readers;

use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\DTOs\OiFrame;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;

/**
 * Maps the *persisted* OI-derived artifacts (MD-3 daily baselines) into OiFrame DTOs
 * (Dataset Explorer, Phase 3). A **boring** reader by design: it returns only what was
 * already computed and stored — currently the opening PCR per session. It deliberately
 * does NOT call OptionChainMigration to derive PCR/max-pain/walls/classification on the
 * fly: that is analytics + classification, which the Reader Rule forbids in the data
 * layer. Richer OI frames require *persisting* them (an ingest/provider concern), not
 * computing them in the read path. Fields with no persisted source stay null.
 */
final class OiDerivedReader implements DatasetReader
{
    public function kind(): DatasetKind
    {
        return DatasetKind::OiDerived;
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        $rows = OptionChainDailyBaseline::query()
            ->where('instrument', $query->instrument)
            ->whereBetween('captured_at', [$query->window->from, $query->window->to])
            ->orderBy('captured_at')
            ->get(['captured_at', 'opening_pcr']);

        $points = $rows->map(fn (OptionChainDailyBaseline $b) => new OiFrame(
            ts: CarbonImmutable::parse($b->captured_at),
            pcr: $b->opening_pcr !== null ? (float) $b->opening_pcr : null,
            // max-pain / walls / classification / atm-shift are computed analytics,
            // not persisted — left null (Reader Rule: no calculation in the data layer).
        ))->all();

        return new DatasetSeries(
            id: new DatasetId($query->kind, $query->instrument, DataSource::Derived, $query->granularity()),
            points: $points,
        );
    }
}
