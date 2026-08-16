<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Header\Query\MarketHeaderReadModel;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sprint 7 · the strengthened Market Context guarantee: the page reads ONE capture, not just one
 * expiry. The resolver pins a single capture (id + captured_at) and every chain card reads that
 * exact row; the selection is deterministic (prefers 'ok', then latest); and repeated reads are
 * stable. Complements MarketContextConsistencyTest (which proves the same-expiry invariant).
 */
class InstrumentContextCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const FRONT = '2026-06-25';

    private const FAR = '2026-07-30';

    private function capture(string $time, float $ref, string $expiry, string $status = 'ok'): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => $expiry,
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $ref, 'atm_strike' => $ref, 'leg_count' => 4,
            'status' => $status, 'source' => 'kotak',
        ]);
        $c->strikes()->createMany([
            ['strike' => $ref - 10, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => $ref + 10, 'ce_oi' => 300, 'pe_oi' => 80],
        ]);

        return $c;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->capture('09:15', 100, self::FRONT);
        $this->capture('10:00', 101, self::FRONT);   // latest 'ok' front — the one to pin
        $this->capture('09:15', 500, self::FAR);
        $this->capture('10:00', 501, self::FAR);
    }

    public function test_context_pins_the_latest_ok_front_capture(): void
    {
        $ctx = app(InstrumentContextResolver::class)->resolve('TIDX');
        $expected = OptionChainCapture::whereDate('expiry_date', self::FRONT)->where('status', 'ok')
            ->orderByDesc('captured_at')->first();

        $this->assertNotNull($ctx->captureId);
        $this->assertSame($expected->id, $ctx->captureId);
        $this->assertTrue($ctx->capturedAt->equalTo(CarbonImmutable::parse($expected->captured_at)));
    }

    public function test_every_chain_card_reads_that_one_capture(): void
    {
        $ctx = app(InstrumentContextResolver::class)->resolve('TIDX');
        $pinned = OptionChainCapture::find($ctx->captureId);

        // Header price is that capture's future_ref, and its asOf is that capture's captured_at.
        $header = app(MarketHeaderReadModel::class)->for('TIDX');
        $this->assertSame(round((float) $pinned->future_ref, 2), $header->price);
        $this->assertTrue($header->asOf->equalTo(CarbonImmutable::parse($pinned->captured_at)));

        // Option Structure's ATM comes from the same capture (atm_strike 101), not the far one.
        $os = app(OptionStructureReadModel::class)->for('TIDX');
        $this->assertSame('101', $os->atmStrike);
    }

    public function test_capture_selection_prefers_ok_over_a_newer_partial(): void
    {
        // A newer PARTIAL front capture must not be pinned over the older complete 'ok' one.
        $this->capture('10:05', 102, self::FRONT, status: 'partial');

        $ctx = app(InstrumentContextResolver::class)->resolve('TIDX');
        $okLatest = OptionChainCapture::whereDate('expiry_date', self::FRONT)->where('status', 'ok')
            ->orderByDesc('captured_at')->first();

        $this->assertSame($okLatest->id, $ctx->captureId);
    }

    public function test_an_override_pins_the_far_expiry_capture_not_the_front(): void
    {
        $front = app(InstrumentContextResolver::class)->resolve('TIDX')->captureId;
        $far = app(InstrumentContextResolver::class)->resolve('TIDX', self::FAR)->captureId;

        $farLatest = OptionChainCapture::whereDate('expiry_date', self::FAR)->orderByDesc('captured_at')->first();

        $this->assertSame($farLatest->id, $far);
        $this->assertNotSame($front, $far, 'front and far must resolve to different captures');
    }

    public function test_resolution_is_deterministic_and_read_models_are_stable(): void
    {
        $resolver = app(InstrumentContextResolver::class);

        $a = $resolver->resolve('TIDX');
        $b = $resolver->resolve('TIDX');
        $this->assertSame($a->captureId, $b->captureId);
        $this->assertTrue($a->asOf->equalTo($b->asOf), 'the live asOf is pinned once per request');

        $os1 = app(OptionStructureReadModel::class)->for('TIDX');
        $os2 = app(OptionStructureReadModel::class)->for('TIDX');
        $this->assertEquals($os1, $os2);
    }
}
