<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Liquidity\Providers\OiMigrationChainSnapshotProvider;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;
use App\Domain\MarketData\Services\OptionChainMigration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Market Context invariant: every chain-based Market Detail read model resolves the SAME
 * expiry through InstrumentContextResolver — front by default — and an override propagates to all of
 * them identically. Two expiries are seeded with deliberately different structure (front: atm 100,
 * call wall 110; far: atm 500, call wall 520); the far one must never leak into a front-context read.
 */
class InstrumentContextConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private const FRONT = '2026-06-25';

    private const FAR = '2026-07-30';

    private function capture(string $time, float $atm, string $expiry, array $strikes): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => $expiry,
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $atm, 'atm_strike' => $atm, 'leg_count' => count($strikes) * 2,
            'status' => 'ok', 'source' => 'kotak',
        ]);
        $c->strikes()->createMany($strikes);

        return $c->load('strikes');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // FRONT expiry — the default context. Call wall sits at 110.
        $open = $this->capture('09:15', 100, self::FRONT, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
        ]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.0, 'captured_at' => $open->captured_at,
        ]);
        $this->capture('10:00', 100, self::FRONT, [
            ['strike' => 90, 'ce_oi' => 60, 'pe_oi' => 320],
            ['strike' => 110, 'ce_oi' => 350, 'pe_oi' => 90],
        ]);

        // FAR expiry — same session, structure at 480/520. Must never surface under a FRONT context.
        $this->capture('09:15', 500, self::FAR, [
            ['strike' => 480, 'ce_oi' => 40, 'pe_oi' => 900],
            ['strike' => 520, 'ce_oi' => 900, 'pe_oi' => 40],
        ]);
        $this->capture('10:00', 500, self::FAR, [
            ['strike' => 480, 'ce_oi' => 45, 'pe_oi' => 950],
            ['strike' => 520, 'ce_oi' => 950, 'pe_oi' => 45],
        ]);
    }

    public function test_resolver_defaults_to_front_and_honours_a_valid_override(): void
    {
        $r = app(InstrumentContextResolver::class);

        $this->assertSame(self::FRONT, $r->resolve('TIDX')?->expiry);
        $this->assertSame(self::FAR, $r->resolve('TIDX', self::FAR)?->expiry);
        // An expiry that was not captured this session cannot blank a card — it falls back to front.
        $this->assertSame(self::FRONT, $r->resolve('TIDX', '2099-01-01')?->expiry);
    }

    public function test_all_market_detail_read_models_resolve_the_same_default_expiry(): void
    {
        $asOf = CarbonImmutable::parse('2026-06-11 10:30', 'Asia/Kolkata')->setTimezone('UTC');

        // Cockpit / migration.
        $view = app(OptionChainMigration::class)->today('TIDX');
        $this->assertSame(self::FRONT, $view->expiry);
        $this->assertSame(110.0, $view->structure->callWall->curStrike);

        // Liquidity card.
        $snap = app(OiMigrationChainSnapshotProvider::class)->forInstrument('TIDX', $asOf);
        $strikes = array_column($snap->callWalls, 'strike');
        $this->assertContains(110.0, $strikes);
        $this->assertNotContains(520.0, $strikes, 'the far expiry must not leak into the Liquidity card');

        // Option Structure card (atm comes from the context-scoped capture) — and it states which
        // expiry it read, so the card is self-explaining.
        $os = app(OptionStructureReadModel::class)->for('TIDX');
        $this->assertSame('100', $os->atmStrike);
        $this->assertSame('25 Jun', $os->expiry);
    }

    public function test_an_expiry_override_propagates_to_every_read_model(): void
    {
        $view = app(OptionChainMigration::class)->today('TIDX', self::FAR);
        $this->assertSame(self::FAR, $view->expiry);
        $this->assertSame(520.0, $view->structure->callWall->curStrike);

        $os = app(OptionStructureReadModel::class)->for('TIDX', self::FAR);
        $this->assertSame('500', $os->atmStrike);
    }
}
