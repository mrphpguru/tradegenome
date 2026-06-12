<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\ReplayFrameStream;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReplayFrameStreamTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $at, bool $withStrikes = false): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => 100, 'future_oi' => 500,
            'atm_strike' => 100, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
        if ($withStrikes) {
            $c->strikes()->create(['strike' => 100, 'ce_oi' => 50, 'pe_oi' => 60]);
        }

        return $c;
    }

    public function test_merges_kinds_by_timestamp_into_ordered_frames(): void
    {
        $a = $this->capture('2026-06-11 09:15:00', withStrikes: true);
        $this->capture('2026-06-11 09:20:00', withStrikes: true);
        OptionChainDailyBaseline::create([   // oi_derived exists only at 09:15
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $a->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.1, 'captured_at' => '2026-06-11 09:15:00',
        ]);

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );

        $frames = app(ReplayFrameStream::class)->stream(
            'TIDX',
            $window,
            [DatasetKind::OptionChain, DatasetKind::Future, DatasetKind::OiDerived],
            DataSource::KotakLive,
        );

        $this->assertCount(2, $frames);
        $this->assertSame('09:15', $frames[0]->ts->format('H:i')); // ordered
        $this->assertSame('09:20', $frames[1]->ts->format('H:i'));

        // 09:15 has all three kinds merged.
        $this->assertNotNull($frames[0]->get(DatasetKind::OptionChain));
        $this->assertNotNull($frames[0]->get(DatasetKind::Future));
        $this->assertNotNull($frames[0]->get(DatasetKind::OiDerived));

        // 09:20 has chain + future but no oi_derived (no baseline) — the merge stays dumb.
        $this->assertNotNull($frames[1]->get(DatasetKind::Future));
        $this->assertNull($frames[1]->get(DatasetKind::OiDerived));
    }
}
