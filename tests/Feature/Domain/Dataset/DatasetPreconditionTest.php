<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\DatasetPrecondition;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatasetPreconditionTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $source, string $at, float $px = 100.0): void
    {
        OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => $px, 'atm_strike' => $px,
            'leg_count' => 0, 'status' => 'ok', 'source' => $source,
        ]);
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-06-10 00:00:00'),
            CarbonImmutable::parse('2026-06-12 23:59:59'),
            Granularity::PerCapture,
        );
    }

    public function test_ready_when_coverage_is_sufficient(): void
    {
        $this->capture('bhavcopy', '2026-06-11 15:30:00');
        $this->capture('bhavcopy', '2026-06-12 15:30:00');

        $result = app(DatasetPrecondition::class)
            ->evaluate(DatasetKind::OptionChain, 'TIDX', $this->window(), DataSource::Bhavcopy);

        $this->assertTrue($result->ready);
        $this->assertSame(100.0, $result->completeness);
        $this->assertSame('sufficient', $result->reason);
    }

    public function test_not_ready_when_coverage_is_thin(): void
    {
        foreach (range(0, 4) as $i) {
            $this->capture('kotak', sprintf('2026-06-12 09:%02d:00', 15 + $i)); // 5 of ~75 → ~6.66%
        }

        $result = app(DatasetPrecondition::class)
            ->evaluate(DatasetKind::OptionChain, 'TIDX', $this->window(), DataSource::KotakLive);

        $this->assertFalse($result->ready);
        $this->assertStringContainsString('below', $result->reason);
    }

    public function test_not_ready_when_there_is_no_data(): void
    {
        $result = app(DatasetPrecondition::class)
            ->evaluate(DatasetKind::OptionChain, 'NOPE', $this->window(), DataSource::KotakLive);

        $this->assertFalse($result->ready);
        $this->assertSame(0.0, $result->completeness);
        $this->assertStringContainsString('no data', $result->reason);
    }
}
