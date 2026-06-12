<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\Catalog\DatabaseDatasetCatalog;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\DatasetRegistrar;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseDatasetCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $at): void
    {
        OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => 100, 'atm_strike' => 100,
            'leg_count' => 0, 'status' => 'ok', 'source' => 'bhavcopy',
        ]);
    }

    private function id(): DatasetId
    {
        return new DatasetId(DatasetKind::OptionChain, 'TIDX', DataSource::Bhavcopy, Granularity::PerCapture);
    }

    public function test_all_and_describe_return_the_registered_summary(): void
    {
        $this->capture('2026-06-11 15:30:00');
        $this->capture('2026-06-12 15:30:00');
        app(DatasetRegistrar::class)->register($this->id(), CarbonImmutable::parse('2026-06-13 10:00:00'));

        $catalog = app(DatabaseDatasetCatalog::class);

        $this->assertCount(1, $catalog->all());

        $descriptor = $catalog->describe($this->id());
        $this->assertNotNull($descriptor);
        $this->assertSame(2, $descriptor->coverage->actualPoints);
        $this->assertSame(100.0, $descriptor->coverage->completeness);
        $this->assertSame('TIDX', $descriptor->id->instrument);
    }

    public function test_describe_returns_null_for_an_unregistered_dataset(): void
    {
        $unknown = new DatasetId(DatasetKind::Candle, 'TIDX', DataSource::SmartApiHistorical, Granularity::M5);

        $this->assertNull(app(DatabaseDatasetCatalog::class)->describe($unknown));
    }

    public function test_coverage_recomputes_live_for_a_specific_window(): void
    {
        $this->capture('2026-06-10 15:30:00');
        $this->capture('2026-06-11 15:30:00');
        $this->capture('2026-06-12 15:30:00');
        app(DatasetRegistrar::class)->register($this->id(), CarbonImmutable::parse('2026-06-13 10:00:00'));

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-12 23:59:59'),
            Granularity::PerCapture,
        );

        $coverage = app(DatabaseDatasetCatalog::class)->coverage($this->id(), $window);

        $this->assertSame(2, $coverage->actualPoints); // only the two in-window sessions
    }
}
