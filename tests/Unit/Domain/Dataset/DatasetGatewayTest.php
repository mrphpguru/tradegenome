<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\Contracts\DatasetCatalog;
use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Exceptions\UnknownDatasetException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class DatasetGatewayTest extends TestCase
{
    /** A reader that stamps its own kind onto the returned series id, so dispatch is observable. */
    private function fakeReader(DatasetKind $kind): DatasetReader
    {
        return new class($kind) implements DatasetReader
        {
            public function __construct(private readonly DatasetKind $k) {}

            public function kind(): DatasetKind
            {
                return $this->k;
            }

            public function read(DatasetQuery $query): DatasetSeries
            {
                return new DatasetSeries(
                    new DatasetId($this->k, $query->instrument, DataSource::KotakLive, $query->granularity()),
                    [],
                );
            }
        };
    }

    private function fakeCatalog(DatasetCoverage $coverage): DatasetCatalog
    {
        return new class($coverage) implements DatasetCatalog
        {
            public function __construct(private readonly DatasetCoverage $coverage) {}

            public function all(): Collection
            {
                return collect([]);
            }

            public function describe(DatasetId $id): ?\App\Domain\Dataset\DTOs\DatasetDescriptor
            {
                return null;
            }

            public function coverage(DatasetId $id, TimeWindow $window): DatasetCoverage
            {
                return $this->coverage;
            }
        };
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-06-01'),
            CarbonImmutable::parse('2026-06-12'),
            Granularity::PerCapture,
        );
    }

    private function coverage(int $actual, float $completeness): DatasetCoverage
    {
        return new DatasetCoverage(
            start: CarbonImmutable::parse('2026-06-01'),
            end: CarbonImmutable::parse('2026-06-12'),
            expectedPoints: 100,
            actualPoints: $actual,
            completeness: $completeness,
        );
    }

    public function test_read_dispatches_to_the_reader_for_the_query_kind(): void
    {
        $gateway = new DatasetGateway(
            [$this->fakeReader(DatasetKind::OptionChain), $this->fakeReader(DatasetKind::Future)],
            $this->fakeCatalog($this->coverage(100, 100.0)),
        );

        $series = $gateway->read(new DatasetQuery(DatasetKind::Future, 'NIFTY', $this->window()));

        $this->assertSame(DatasetKind::Future, $series->id->kind);   // the Future reader handled it
        $this->assertSame('NIFTY', $series->id->instrument);
    }

    public function test_read_throws_for_an_unregistered_kind(): void
    {
        $gateway = new DatasetGateway(
            [$this->fakeReader(DatasetKind::OptionChain)],
            $this->fakeCatalog($this->coverage(100, 100.0)),
        );

        $this->expectException(UnknownDatasetException::class);

        $gateway->read(new DatasetQuery(DatasetKind::Candle, 'NIFTY', $this->window()));
    }

    public function test_supports_reports_registered_kinds(): void
    {
        $gateway = new DatasetGateway(
            [$this->fakeReader(DatasetKind::OptionChain)],
            $this->fakeCatalog($this->coverage(100, 100.0)),
        );

        $this->assertTrue($gateway->supports(DatasetKind::OptionChain));
        $this->assertFalse($gateway->supports(DatasetKind::Candle));
    }

    public function test_has_gates_on_completeness_and_non_emptiness(): void
    {
        $window = $this->window();

        $complete = new DatasetGateway([], $this->fakeCatalog($this->coverage(100, 99.0)));
        $this->assertTrue($complete->has(DatasetKind::OptionChain, 'NIFTY', $window, DataSource::KotakLive));

        $thin = new DatasetGateway([], $this->fakeCatalog($this->coverage(40, 40.0)));
        $this->assertFalse($thin->has(DatasetKind::OptionChain, 'NIFTY', $window, DataSource::KotakLive));

        $empty = new DatasetGateway([], $this->fakeCatalog($this->coverage(0, 0.0)));
        $this->assertFalse($empty->has(DatasetKind::OptionChain, 'NIFTY', $window, DataSource::KotakLive));

        // Custom floor: 96% coverage passes a 95 floor but fails a 98 floor.
        $partial = new DatasetGateway([], $this->fakeCatalog($this->coverage(96, 96.0)));
        $this->assertTrue($partial->has(DatasetKind::OptionChain, 'NIFTY', $window, DataSource::KotakLive, 95.0));
        $this->assertFalse($partial->has(DatasetKind::OptionChain, 'NIFTY', $window, DataSource::KotakLive, 98.0));
    }

    public function test_catalog_surface_delegates_to_the_catalog(): void
    {
        $gateway = new DatasetGateway([], $this->fakeCatalog($this->coverage(10, 50.0)));

        $this->assertTrue($gateway->catalog()->isEmpty());
        $this->assertSame(
            50.0,
            $gateway->coverage(
                new DatasetId(DatasetKind::OptionChain, 'NIFTY', DataSource::KotakLive, Granularity::PerCapture),
                $this->window(),
            )->completeness,
        );
    }
}
