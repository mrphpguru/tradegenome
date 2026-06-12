<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\Support\Dataset\FakeBacktestConsumer;
use Tests\TestCase;

/**
 * Validates the SSOT concept (Dataset Explorer, Phase 4): a consumer reads market data
 * only through the gateway, and is structurally unable to do otherwise.
 */
class FakeBacktestConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_consumer_reads_market_data_through_the_gateway(): void
    {
        foreach (['2026-06-11 15:30:00', '2026-06-12 15:30:00'] as $at) {
            OptionChainCapture::create([
                'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
                'captured_at' => $at, 'future_ref' => 100, 'future_oi' => 500,
                'atm_strike' => 100, 'leg_count' => 0, 'status' => 'ok', 'source' => 'bhavcopy',
            ]);
        }

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-12 23:59:59'),
            Granularity::PerCapture,
        );

        $bars = app(FakeBacktestConsumer::class)->barsAvailable('TIDX', $window, DataSource::Bhavcopy);

        $this->assertSame(2, $bars); // complete EOD coverage → precondition passes → 2 bars
    }

    public function test_consumer_depends_only_on_the_dataset_public_surface(): void
    {
        // Structural SSOT proof: every constructor dependency lives in the Dataset
        // context — there is no storage model / MD-3 service to read data any other way.
        $constructor = (new ReflectionClass(FakeBacktestConsumer::class))->getConstructor();

        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType()?->getName();
            $this->assertStringStartsWith(
                'App\Domain\Dataset\\',
                (string) $type,
                "FakeBacktestConsumer depends on [{$type}] outside the Dataset public surface.",
            );
        }
    }
}
