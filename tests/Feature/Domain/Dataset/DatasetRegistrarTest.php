<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Enums\Health;
use App\Domain\Dataset\Services\DatasetRegistrar;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatasetRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $source, string $at, string $instrument = 'TIDX', float $px = 100.0): void
    {
        OptionChainCapture::create([
            'underlying' => $instrument, 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => $px, 'atm_strike' => $px,
            'leg_count' => 0, 'status' => 'ok', 'source' => $source,
        ]);
    }

    private function id(string $instrument = 'TIDX', DataSource $source = DataSource::Bhavcopy): DatasetId
    {
        return new DatasetId(DatasetKind::OptionChain, $instrument, $source, Granularity::PerCapture);
    }

    public function test_registers_a_catalog_row_and_is_idempotent(): void
    {
        $this->capture('bhavcopy', '2026-06-11 15:30:00');
        $this->capture('bhavcopy', '2026-06-12 15:30:00');
        $now = CarbonImmutable::parse('2026-06-13 10:00:00');

        $registrar = app(DatasetRegistrar::class);
        $descriptor = $registrar->register($this->id(), $now);

        $this->assertDatabaseCount('datasets', 1);
        $this->assertSame(2, $descriptor->coverage->actualPoints);
        $this->assertSame(Health::Fresh, $descriptor->health); // recent, no gaps

        $registrar->register($this->id(), $now); // re-run
        $this->assertDatabaseCount('datasets', 1); // upsert, not duplicate
    }

    public function test_stale_when_the_latest_point_is_old(): void
    {
        $this->capture('bhavcopy', '2026-06-01 15:30:00');
        $now = CarbonImmutable::parse('2026-06-12 10:00:00'); // 11 days later > 96h EOD floor

        $descriptor = app(DatasetRegistrar::class)->register($this->id(), $now);

        $this->assertSame(Health::Stale, $descriptor->health);
    }

    public function test_empty_when_no_captures_exist(): void
    {
        $descriptor = app(DatasetRegistrar::class)->register($this->id('NOPE'), CarbonImmutable::parse('2026-06-12'));

        $this->assertSame(Health::Empty, $descriptor->health);
        $this->assertSame(0, $descriptor->coverage->actualPoints);
    }

    public function test_partial_when_a_session_is_incomplete(): void
    {
        foreach (range(0, 4) as $i) {
            $this->capture('kotak', sprintf('2026-06-12 09:%02d:00', 15 + $i), 'TIDX', 100 - $i * 0.5);
        }
        $now = CarbonImmutable::parse('2026-06-12 16:00:00'); // same day → not stale

        $descriptor = app(DatasetRegistrar::class)->register($this->id('TIDX', DataSource::KotakLive), $now);

        $this->assertSame(Health::Partial, $descriptor->health); // gaps present, fresh
    }
}
