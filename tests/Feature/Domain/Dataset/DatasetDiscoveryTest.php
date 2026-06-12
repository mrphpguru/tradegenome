<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Services\DatasetDiscovery;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatasetDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $instrument, string $exchange, string $source, string $at): void
    {
        OptionChainCapture::create([
            'underlying' => $instrument, 'exchange' => $exchange, 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => 100, 'atm_strike' => 100,
            'leg_count' => 0, 'status' => 'ok', 'source' => $source,
        ]);
    }

    public function test_discovers_option_chain_and_future_datasets_per_instrument_source(): void
    {
        $this->capture('TIDX', 'nse_fo', 'kotak', '2026-06-12 09:15:00');
        $this->capture('TIDX', 'nse_fo', 'kotak', '2026-06-12 09:20:00'); // same combo, no extra dataset
        $this->capture('ACME', 'mcx_fo', 'bhavcopy', '2026-06-12 23:30:00');

        $ids = collect(app(DatasetDiscovery::class)->discover());

        // 2 (instrument, source) combos × 2 kinds = 4 datasets.
        $this->assertCount(4, $ids);
        $this->assertEqualsCanonicalizing(['ACME', 'TIDX'], $ids->pluck('instrument')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(
            [DatasetKind::OptionChain, DatasetKind::Future],
            $ids->pluck('kind')->unique()->values()->all(),
        );

        $tidx = $ids->first(fn ($id) => $id->instrument === 'TIDX');
        $this->assertSame(DataSource::KotakLive, $tidx->source);
    }
}
