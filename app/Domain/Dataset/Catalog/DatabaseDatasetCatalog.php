<?php

namespace App\Domain\Dataset\Catalog;

use App\Domain\Dataset\Contracts\DatasetCatalog;
use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetDescriptor;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Enums\Health;
use App\Domain\Dataset\Enums\Segment;
use App\Domain\Dataset\Models\Dataset;
use App\Domain\Dataset\Services\CoverageScanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Registry-backed catalog (Dataset Explorer context, Phase 2). `all()`/`describe()`
 * return the stored summary (fast); `coverage(id, window)` recomputes live for a
 * specific window via the scanner (the precondition path for has()). Read-only — the
 * registrar is the only writer.
 */
final class DatabaseDatasetCatalog implements DatasetCatalog
{
    public function __construct(private readonly CoverageScanner $scanner) {}

    /** @return Collection<int, DatasetDescriptor> */
    public function all(): Collection
    {
        return Dataset::query()->orderBy('instrument')->orderBy('kind')->get()
            ->map(fn (Dataset $row) => $this->toDescriptor($row));
    }

    public function describe(DatasetId $id): ?DatasetDescriptor
    {
        $row = Dataset::query()
            ->where('kind', $id->kind->value)
            ->where('instrument', $id->instrument)
            ->where('source', $id->source->value)
            ->where('granularity', $id->granularity->value)
            ->first();

        return $row === null ? null : $this->toDescriptor($row);
    }

    public function coverage(DatasetId $id, TimeWindow $window): DatasetCoverage
    {
        return $this->scanner->scan($id, $window);
    }

    private function toDescriptor(Dataset $row): DatasetDescriptor
    {
        $id = new DatasetId(
            DatasetKind::from($row->kind),
            $row->instrument,
            DataSource::from($row->source),
            Granularity::from($row->granularity),
        );

        $meta = $row->metadata_json ?? [];
        $coverage = new DatasetCoverage(
            start: $row->coverage_start ? CarbonImmutable::parse($row->coverage_start) : null,
            end: $row->coverage_end ? CarbonImmutable::parse($row->coverage_end) : null,
            expectedPoints: (int) $row->expected_points,
            actualPoints: (int) $row->point_count,
            completeness: (float) $row->completeness,
            gaps: $this->gapsFromMeta($meta, $id->granularity),
            regimeSessions: $meta['regime_sessions'] ?? [],
        );

        return new DatasetDescriptor(
            id: $id,
            segment: $row->segment ? (Segment::tryFrom($row->segment) ?? Segment::NseFo) : Segment::NseFo,
            coverage: $coverage,
            pointCount: (int) $row->point_count,
            lastRefreshedAt: $row->last_refreshed_at ? CarbonImmutable::parse($row->last_refreshed_at) : null,
            health: Health::from($row->health),
            schemaVersion: (int) $row->schema_version,
        );
    }

    /** @return TimeWindow[] */
    private function gapsFromMeta(array $meta, Granularity $granularity): array
    {
        return array_map(
            fn (array $g) => new TimeWindow(
                CarbonImmutable::parse($g['from']),
                CarbonImmutable::parse($g['to']),
                $granularity,
            ),
            $meta['gaps'] ?? [],
        );
    }
}
