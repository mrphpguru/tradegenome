<?php

namespace App\Domain\Dataset;

use App\Domain\Dataset\Contracts\DatasetCatalog;
use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetDescriptor;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Exceptions\UnknownDatasetException;
use Illuminate\Support\Collection;

/**
 * The single public read facade of the Dataset Explorer context — and the
 * single-source-of-truth seam every downstream feature (Validation, Replay, Backtest,
 * AI, Notebook) must read market data through. It routes reads to the kind-specific
 * reader and delegates discovery/coverage to the catalog. No consumer should touch
 * option_chain_captures / market_candles / MD-3 services directly (Phase 4 guards it).
 */
final class DatasetGateway
{
    /** Default completeness floor a window must meet to count as "present" for backtest/replay. */
    public const DEFAULT_MIN_COMPLETENESS = 95.0;

    /** @var array<string, DatasetReader> keyed by DatasetKind value */
    private array $readers = [];

    /** @param iterable<DatasetReader> $readers */
    public function __construct(
        iterable $readers,
        private readonly DatasetCatalog $catalog,
    ) {
        foreach ($readers as $reader) {
            $this->readers[$reader->kind()->value] = $reader;
        }
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        return $this->readerFor($query->kind)->read($query);
    }

    /** @return Collection<int, DatasetDescriptor> */
    public function catalog(): Collection
    {
        return $this->catalog->all();
    }

    public function describe(DatasetId $id): ?DatasetDescriptor
    {
        return $this->catalog->describe($id);
    }

    public function coverage(DatasetId $id, TimeWindow $window): DatasetCoverage
    {
        return $this->catalog->coverage($id, $window);
    }

    /**
     * Precondition gate for Backtest/Replay: is this dataset present and complete enough
     * over the window? Refusing here is what stops confident-looking runs over thin data.
     */
    public function has(
        DatasetKind $kind,
        string $instrument,
        TimeWindow $window,
        DataSource $source,
        float $minCompleteness = self::DEFAULT_MIN_COMPLETENESS,
    ): bool {
        $coverage = $this->coverage(new DatasetId($kind, $instrument, $source, $window->granularity), $window);

        return ! $coverage->isEmpty() && $coverage->completeness >= $minCompleteness;
    }

    public function supports(DatasetKind $kind): bool
    {
        return isset($this->readers[$kind->value]);
    }

    private function readerFor(DatasetKind $kind): DatasetReader
    {
        return $this->readers[$kind->value]
            ?? throw new UnknownDatasetException("No reader registered for dataset kind [{$kind->value}].");
    }
}
