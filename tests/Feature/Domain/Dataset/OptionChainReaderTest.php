<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\ChainSnapshot;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Readers\OptionChainReader;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionChainReaderTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $at, string $source = 'kotak', float $atm = 100.0): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => $atm, 'atm_strike' => $atm,
            'leg_count' => 0, 'status' => 'ok', 'source' => $source,
        ]);
        $c->strikes()->createMany([
            ['strike' => 95, 'ce_oi' => 10, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 120, 'pe_oi' => 150],
            ['strike' => 105, 'ce_oi' => 280, 'pe_oi' => 40],
        ]);

        return $c;
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );
    }

    public function test_maps_captures_and_strikes_into_chain_snapshots(): void
    {
        $this->capture('2026-06-11 09:15:00');

        $series = app(OptionChainReader::class)->read(
            new DatasetQuery(DatasetKind::OptionChain, 'TIDX', $this->window()),
        );

        $this->assertCount(1, $series->points);
        /** @var ChainSnapshot $snap */
        $snap = $series->points[0];
        $this->assertInstanceOf(ChainSnapshot::class, $snap);
        $this->assertSame('2026-06-25', $snap->expiry);
        $this->assertSame(100.0, $snap->atm);
        $this->assertCount(3, $snap->strikes);
        $this->assertSame(95.0, $snap->strikes[0]->strike);
        $this->assertSame(300.0, $snap->strikes[0]->peOi);
        $this->assertSame(DataSource::KotakLive, $series->id->source); // inferred from data
    }

    public function test_filters_by_window_and_source(): void
    {
        $this->capture('2026-06-10 09:15:00');             // out of window
        $this->capture('2026-06-11 09:15:00', 'kotak');
        $this->capture('2026-06-11 15:30:00', 'bhavcopy'); // different source, in window

        $reader = app(OptionChainReader::class);

        $all = $reader->read(new DatasetQuery(DatasetKind::OptionChain, 'TIDX', $this->window()));
        $this->assertCount(2, $all->points); // both sources, in window

        $kotak = $reader->read(new DatasetQuery(DatasetKind::OptionChain, 'TIDX', $this->window(), DataSource::KotakLive));
        $this->assertCount(1, $kotak->points); // source-pinned
    }
}
