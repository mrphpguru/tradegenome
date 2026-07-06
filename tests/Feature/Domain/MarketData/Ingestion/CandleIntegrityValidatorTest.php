<?php

namespace Tests\Feature\Domain\MarketData\Ingestion;

use App\Domain\MarketData\Ingestion\Contracts\SessionAuthority;
use App\Domain\MarketData\Ingestion\DTOs\IncomingCandle;
use App\Domain\MarketData\Ingestion\Services\CandleIntegrityValidator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CandleIntegrityValidatorTest extends TestCase
{
    private function candle(array $over = []): IncomingCandle
    {
        return IncomingCandle::fromArray(array_merge([
            'instrument' => 'NIFTY', 'exchange' => 'nse_idx', 'granularity' => 'm1',
            'ts' => '2026-07-06T09:15:00+00:00',
            'open' => 100, 'high' => 105, 'low' => 98, 'close' => 102, 'volume' => 500, 'oi' => 10,
        ], $over));
    }

    public function test_a_well_formed_candle_is_valid(): void
    {
        $this->assertTrue((new CandleIntegrityValidator)->isValid($this->candle()));
    }

    public function test_rejects_high_below_low(): void
    {
        $v = (new CandleIntegrityValidator)->validate($this->candle(['high' => 90, 'low' => 95, 'open' => 92, 'close' => 93]));
        $this->assertContains('high_below_low', $v);
    }

    public function test_rejects_open_or_close_outside_high_low_range(): void
    {
        $v = (new CandleIntegrityValidator)->validate($this->candle(['open' => 120, 'close' => 80]));
        $this->assertContains('open_out_of_range', $v);
        $this->assertContains('close_out_of_range', $v);
    }

    public function test_rejects_non_positive_prices(): void
    {
        $v = (new CandleIntegrityValidator)->validate($this->candle(['low' => 0, 'open' => 0]));
        $this->assertContains('low_non_positive', $v);
        $this->assertContains('open_non_positive', $v);
    }

    public function test_rejects_negative_volume_and_oi(): void
    {
        $v = (new CandleIntegrityValidator)->validate($this->candle(['volume' => -1, 'oi' => -5]));
        $this->assertContains('volume_negative', $v);
        $this->assertContains('oi_negative', $v);
    }

    public function test_index_null_volume_and_oi_are_allowed(): void
    {
        $c = $this->candle();
        $c = new IncomingCandle('NIFTY', 'nse_idx', 'm1', CarbonImmutable::parse('2026-07-06T09:15:00Z'),
            100, 105, 98, 102, null, null);
        $this->assertTrue((new CandleIntegrityValidator)->isValid($c));
    }

    public function test_rejects_out_of_session_timestamp_via_authority(): void
    {
        $closed = new class implements SessionAuthority {
            public function isWithinSession(string $exchange, CarbonImmutable $ts): bool
            {
                return false;   // e.g. holiday / after close
            }
        };
        $v = (new CandleIntegrityValidator($closed))->validate($this->candle());
        $this->assertContains('out_of_session', $v);
    }

    public function test_no_session_authority_skips_session_check(): void
    {
        // Structural checks still run; session check is simply not applied when no authority is wired.
        $this->assertTrue((new CandleIntegrityValidator(null))->isValid($this->candle()));
    }
}
