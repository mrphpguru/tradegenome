<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\OptionChainMigration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionChainMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $atm, array $strikes, string $expiry = '2026-06-25'): OptionChainCapture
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

    public function test_builds_full_migration_view_against_the_baseline(): void
    {
        // Open: ATM 100, call wall 110, put wall 90.
        $open = $this->capture('09:15', 100, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 150],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
            ['strike' => 120, 'ce_oi' => 80, 'pe_oi' => 40],
        ]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.07,
            'captured_at' => $open->captured_at,
        ]);

        // Current: ATM 110 (shifted +10); call wall migrates 110 → 120; puts written below.
        $this->capture('10:00', 110, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 350],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 250],
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
            ['strike' => 120, 'ce_oi' => 400, 'pe_oi' => 40],
        ]);

        $v = (new OptionChainMigration)->today('TIDX');
        $this->assertNotNull($v);

        // ATM shift
        $this->assertSame(100.0, $v->structure->openAtm);
        $this->assertSame(110.0, $v->structure->curAtm);
        $this->assertSame(10.0, $v->structure->atmShift);

        // Writer signals at the active strikes
        $s120 = $v->strikes->firstWhere('strike', 120.0);
        $this->assertSame(320, $s120->ceDelta);
        $this->assertSame('Call Writing', $s120->ceSignal);
        $s110 = $v->strikes->firstWhere('strike', 110.0);
        $this->assertSame('Call Covering', $s110->ceSignal); // 300 → 150
        $s100 = $v->strikes->firstWhere('strike', 100.0);
        $this->assertSame('Put Writing', $s100->peSignal);   // 150 → 250

        // Walls
        $this->assertSame(110.0, $v->structure->callWall->openStrike);
        $this->assertSame(120.0, $v->structure->callWall->curStrike);
        $this->assertSame(10.0, $v->structure->callWall->shift);
        $this->assertSame(90.0, $v->structure->putWall->curStrike);

        // Flow
        $this->assertSame(170, $v->flow->netCe);  // +320 − 150
        $this->assertSame(270, $v->flow->netPe);  // +50 +100 +120
        $this->assertStringContainsString('Put-writing dominant', $v->flow->bias);

        // Score: bullish lean, transparent drivers summing the weighted contributions
        $this->assertGreaterThan(0, $v->score->net);
        $this->assertCount(5, $v->score->drivers);
        $this->assertSame(100, array_sum(array_column($v->score->drivers, 'weight')));

        // Alerts include the 120 CE writing surge + the wall/ATM migrations
        $this->assertTrue($v->alerts->contains(fn ($a) => $a->type === 'OI addition' && $a->strike === 120.0));
        $this->assertTrue($v->alerts->contains(fn ($a) => $a->type === 'ATM shift'));

        // Timeline has both captures
        $this->assertCount(2, $v->timeline);
        $this->assertSame('09:15', $v->timeline->first()->time);
    }

    public function test_replay_reconstructs_a_past_frame_as_of_a_capture(): void
    {
        $open = $this->capture('09:15', 100, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 150],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
        ]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.07, 'captured_at' => $open->captured_at,
        ]);
        $mid = $this->capture('10:00', 110, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 350],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 250],
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
        ]);

        $m = new OptionChainMigration;

        $this->assertSame(['2026-06-11'], $m->availableDates('TIDX')->all());
        $this->assertCount(2, $m->frames('TIDX', '2026-06-11'));

        // As-of the OPEN capture: it IS the baseline → no shift, timeline of one.
        $atOpen = $m->asOf('TIDX', $open->id);
        $this->assertSame(0.0, $atOpen->structure->atmShift);
        $this->assertCount(1, $atOpen->timeline);

        // As-of the mid capture: migration vs the baseline, timeline up to that point.
        $atMid = $m->asOf('TIDX', $mid->id);
        $this->assertSame(10.0, $atMid->structure->atmShift);
        $this->assertCount(2, $atMid->timeline);
    }

    public function test_timeline_and_recent_flow_are_scoped_to_the_current_expiry(): void
    {
        // Front expiry — the contracts the whole view is built from.
        $open = $this->capture('09:15', 100, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
        ], '2026-06-25');
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.07, 'captured_at' => $open->captured_at,
        ]);

        // A DIFFERENT expiry captured in the same session, with walls (520 CE / 480 PE) that must
        // never leak into this view. Before the fix, timeline() and recentFlow() swept these in.
        $this->capture('09:15', 500, [
            ['strike' => 480, 'ce_oi' => 10, 'pe_oi' => 9000],
            ['strike' => 520, 'ce_oi' => 9000, 'pe_oi' => 10],
        ], '2026-07-30');
        $this->capture('09:45', 500, [
            ['strike' => 480, 'ce_oi' => 10, 'pe_oi' => 9000],
            ['strike' => 520, 'ce_oi' => 9000, 'pe_oi' => 10],
        ], '2026-07-30');

        // Front-expiry current, strictly the latest capture → today() anchors here.
        $this->capture('10:00', 110, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 350],
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
            ['strike' => 120, 'ce_oi' => 400, 'pe_oi' => 40],
        ], '2026-06-25');

        $v = (new OptionChainMigration)->today('TIDX');
        $this->assertNotNull($v);
        $this->assertSame('2026-06-25', $v->expiry);

        // Timeline holds ONLY the front-expiry captures (09:15, 10:00) — the 09:45 far-expiry snapshot
        // is gone. Before the fix this was 3 points with 520/480 walls blended in.
        $this->assertSame(['09:15', '10:00'], $v->timeline->pluck('time')->all());
        $this->assertTrue(
            $v->timeline->every(fn ($p) => $p->ceWall !== 520.0 && $p->peWall !== 480.0),
            'far-expiry walls must not appear in the timeline',
        );

        // recentFlow's prior is the front-expiry open (09:15), not the far expiry's later 09:45 snapshot.
        $this->assertSame('09:15', $v->recentSince);
    }

    public function test_null_until_baseline_exists(): void
    {
        $this->capture('10:00', 100, [['strike' => 100, 'ce_oi' => 1, 'pe_oi' => 1]]);

        $this->assertNull((new OptionChainMigration)->today('TIDX')); // no baseline row yet
    }
}
