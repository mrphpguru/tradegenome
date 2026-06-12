<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\ChainSnapshot;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\OiFrame;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Exceptions\UnknownDatasetException;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3 acceptance: DatasetGateway::read() is REAL for the three capture-backed kinds
 * (option_chain / oi_derived / future) and still throws for the kinds whose stores/feeds
 * don't exist yet (candle / quote / tick). Real, not complete.
 */
class GatewayReadTest extends TestCase
{
    use RefreshDatabase;

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );
    }

    private function seedFixture(): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => '2026-06-11 09:15:00', 'future_ref' => 18400, 'future_oi' => 900,
            'atm_strike' => 18400, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
        $capture->strikes()->create(['strike' => 18400, 'ce_oi' => 100, 'pe_oi' => 120]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $capture->id,
            'opening_spot' => 18400, 'opening_atm' => 18400, 'opening_pcr' => 1.2, 'captured_at' => '2026-06-11 09:15:00',
        ]);
    }

    public function test_read_is_real_for_the_three_wired_kinds(): void
    {
        $this->seedFixture();
        $gateway = app(DatasetGateway::class);

        $chain = $gateway->read(new DatasetQuery(DatasetKind::OptionChain, 'TIDX', $this->window()));
        $this->assertInstanceOf(ChainSnapshot::class, $chain->points[0]);

        $future = $gateway->read(new DatasetQuery(DatasetKind::Future, 'TIDX', $this->window()));
        $this->assertInstanceOf(Bar::class, $future->points[0]);

        $oi = $gateway->read(new DatasetQuery(DatasetKind::OiDerived, 'TIDX', $this->window()));
        $this->assertInstanceOf(OiFrame::class, $oi->points[0]);
        $this->assertSame(1.2, $oi->points[0]->pcr);
    }

    public function test_read_still_throws_for_kinds_without_a_reader(): void
    {
        $gateway = app(DatasetGateway::class);

        $this->assertTrue($gateway->supports(DatasetKind::Candle)); // wired in Phase 5
        $this->assertFalse($gateway->supports(DatasetKind::Tick));  // no feed yet

        $this->expectException(UnknownDatasetException::class);
        $gateway->read(new DatasetQuery(DatasetKind::Tick, 'TIDX', new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::Tick,
        )));
    }
}
