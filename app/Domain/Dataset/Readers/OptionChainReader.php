<?php

namespace App\Domain\Dataset\Readers;

use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\ChainSnapshot;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\DTOs\StrikeRow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Maps stored option-chain captures (MD-2) into ChainSnapshot DTOs (Dataset Explorer,
 * Phase 3). A **boring** reader: it projects persisted rows, nothing more — no PCR,
 * no max-pain, no classification (those are analytics and belong to consumers, not the
 * data layer). See the Reader Rule in docs/DATASET_EXPLORER_ROADMAP.md.
 */
final class OptionChainReader implements DatasetReader
{
    public function kind(): DatasetKind
    {
        return DatasetKind::OptionChain;
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        $sourceFilter = $this->captureSource($query->source);

        $rows = OptionChainCapture::query()
            ->with('strikes')
            ->where('underlying', $query->instrument)
            ->when($sourceFilter, fn ($q) => $q->where('source', $sourceFilter))
            ->whereBetween('captured_at', [$query->window->from, $query->window->to])
            ->orderBy('captured_at')
            ->get();

        $points = $rows->map(fn (OptionChainCapture $c) => new ChainSnapshot(
            ts: CarbonImmutable::parse($c->captured_at),
            expiry: $c->expiry_date?->toDateString(),
            atm: $c->atm_strike !== null ? (float) $c->atm_strike : null,
            strikes: $c->strikes->map(fn ($s) => new StrikeRow(
                strike: (float) $s->strike,
                ceOi: $s->ce_oi !== null ? (float) $s->ce_oi : null,
                peOi: $s->pe_oi !== null ? (float) $s->pe_oi : null,
            ))->all(),
            futureRef: $c->future_ref !== null ? (float) $c->future_ref : null,
        ))->all();

        $source = $query->source ?? ($rows->isNotEmpty()
            ? DataSource::fromCaptureSource($rows->first()->source)
            : DataSource::Derived);

        return new DatasetSeries(
            id: new DatasetId($query->kind, $query->instrument, $source, $query->granularity()),
            points: $points,
        );
    }

    private function captureSource(?DataSource $source): ?string
    {
        return match ($source) {
            DataSource::KotakLive => 'kotak',
            DataSource::Bhavcopy  => 'bhavcopy',
            DataSource::Seed      => 'seed',
            default               => null, // null query source → read all sources
        };
    }
}
