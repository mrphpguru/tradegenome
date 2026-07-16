<?php

namespace Tests\Feature\Domain\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OptionStructureReplay;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionStructureReplayTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Persist one captured minute with the given per-strike PE/CE OI.
     *
     * @param  array<int|float, array{pe: int, ce: int}>  $strikes
     */
    private function minute(string $time, float $spot, float $atm, array $strikes): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => "2026-07-16 {$time}", 'future_ref' => $spot, 'atm_strike' => $atm,
            'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ($strikes as $strike => $oi) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $oi['ce'], 'pe_oi' => $oi['pe'],
                'ce_ltp' => 10, 'pe_ltp' => 10, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }

    public function test_it_stays_silent_when_structure_does_not_change(): void
    {
        // Same leaders three minutes running: it speaks once (first observation), then nothing.
        foreach (['09:15:00', '09:16:00', '09:17:00'] as $t) {
            $this->minute($t, 81480, 81500, [
                81000 => ['pe' => 120000, 'ce' => 40000],
                82000 => ['pe' => 30000, 'ce' => 110000],
            ]);
        }

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');

        $this->assertSame(3, $result->minutesObserved);
        // First minute establishes both leaders (2 utterances), then two silent minutes.
        $this->assertSame(2, $result->spokenCount());
        $this->assertSame(1, $result->silentMinutes());
    }

    public function test_it_speaks_when_the_dominant_put_wall_changes(): void
    {
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);
        // 80500 overtakes 81000 as the highest PE OI, by well over the 5% margin.
        $this->minute('10:30:00', 81450, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            80500 => ['pe' => 160000, 'ce' => 20000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $events = array_map(fn ($u) => $u->event, $result->utterances);

        $this->assertContains('put_wall_change', $events);
        // The first put_wall_change is the 09:15 establishing line; the overtaking is the later one.
        $change = collect($result->utterances)->where('event', 'put_wall_change')->last();
        $this->assertStringContainsString('80,500', $change->sentence);
        $this->assertStringContainsString('overtaking 81,000', $change->sentence);
        $this->assertNotEmpty($change->evidence);
    }

    public function test_a_photo_finish_below_the_margin_stays_silent(): void
    {
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            80500 => ['pe' => 118000, 'ce' => 20000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);
        // 80500 nudges ahead by ~1% — under the 5% margin, so no interruption.
        $this->minute('09:16:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            80500 => ['pe' => 121000, 'ce' => 20000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $putChanges = collect($result->utterances)
            ->where('event', 'put_wall_change')
            ->where('at.timestamp', '>', now()->parse('2026-07-16 09:15:30')->timestamp);

        $this->assertCount(0, $putChanges, 'a sub-margin lead change must not be announced');
    }

    public function test_it_reports_spot_crossing_the_put_wall(): void
    {
        // Spot above the 81000 put wall…
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);
        // …then spot drops below it.
        $this->minute('13:00:00', 80900, 81000, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 110000],
        ]);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $cross = collect($result->utterances)->firstWhere('event', 'spot_cross_put');

        $this->assertNotNull($cross);
        $this->assertStringContainsString('below', $cross->sentence);
        $this->assertStringContainsString('81,000', $cross->sentence);
    }

    /** A realistic 100-wide strike grid around spot, so the analyst infers a 100 strike step. */
    private function grid(): array
    {
        $walls = [];
        foreach (range(77000, 78000, 100) as $strike) {
            $walls[$strike] = ['pe' => $strike <= 77500 ? 400000 : 50000, 'ce' => $strike >= 77500 ? 400000 : 50000];
        }

        return $walls;
    }

    public function test_atm_hovering_one_strike_each_way_is_not_narrated(): void
    {
        // Spot sits on the 77500/77600 boundary; ATM ticks 77500↔77600 (one 100-wide step) for four
        // minutes. A single-step oscillation is below the 2-step bar — the analyst stays silent.
        $g = $this->grid();
        $this->minute('09:15:00', 77550, 77500, $g);
        $this->minute('09:16:00', 77560, 77600, $g);
        $this->minute('09:17:00', 77545, 77500, $g);
        $this->minute('09:18:00', 77565, 77600, $g);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $atm = collect($result->utterances)->where('event', 'atm_shift');

        $this->assertCount(0, $atm, 'a one-strike ATM hover must stay silent');
    }

    public function test_atm_trending_two_strikes_and_holding_is_narrated(): void
    {
        // ATM moves 77500 → 77300 (two steps) and HOLDS for the confirmation window (3 min) — a
        // genuine trend, announced once after it confirms.
        $g = $this->grid();
        $this->minute('09:15:00', 77480, 77500, $g);
        $this->minute('11:00:00', 77280, 77300, $g);
        $this->minute('11:01:00', 77282, 77300, $g);
        $this->minute('11:02:00', 77278, 77300, $g);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $atm = collect($result->utterances)->where('event', 'atm_shift');

        $this->assertCount(1, $atm, 'a held two-step ATM move should be announced once');
        $this->assertStringContainsString('77,300', $atm->first()->sentence);
    }

    public function test_atm_round_trip_before_confirmation_is_not_narrated(): void
    {
        // ATM jumps to 77300 but snaps back to 77500 within the confirmation window — never said.
        $g = $this->grid();
        $this->minute('09:15:00', 77480, 77500, $g);
        $this->minute('11:00:00', 77280, 77300, $g);
        $this->minute('11:01:00', 77470, 77500, $g);
        $this->minute('11:02:00', 77485, 77500, $g);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $atm = collect($result->utterances)->where('event', 'atm_shift');

        $this->assertCount(0, $atm, 'an unconfirmed ATM round-trip must stay silent');
    }

    public function test_spot_jittering_across_a_wall_reports_once_not_every_tick(): void
    {
        // Establish the call wall with spot below it, then jitter spot within a few points of 78000.
        $walls = [77000 => ['pe' => 400000, 'ce' => 50000], 78000 => ['pe' => 50000, 'ce' => 400000]];
        $this->minute('09:15:00', 77600, 77600, $walls);
        $this->minute('09:16:00', 78010, 78000, $walls);   // barely over — inside the buffer band
        $this->minute('09:17:00', 77990, 78000, $walls);
        $this->minute('09:18:00', 78015, 78000, $walls);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $crosses = collect($result->utterances)->where('event', 'spot_cross_call');

        $this->assertLessThanOrEqual(1, $crosses->count(), 'a sub-buffer wiggle must not re-announce each tick');
    }

    public function test_a_cross_of_a_pin_strike_is_announced_once_not_per_side(): void
    {
        // Put and call OI both peak at 7700 (a pin) — spot crossing it must fire ONE utterance,
        // worded as "the 7700 wall", not a put-wall line and a call-wall line for the same event.
        $pin = [7600 => ['pe' => 100000, 'ce' => 30000], 7700 => ['pe' => 200000, 'ce' => 200000], 7800 => ['pe' => 30000, 'ce' => 100000]];
        $this->minute('09:15:00', 7650, 7700, $pin);   // spot below the pin
        $this->minute('12:00:00', 7740, 7700, $pin);   // spot clears above it

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');
        $crosses = collect($result->utterances)->filter(fn ($u) => str_contains($u->event, 'spot_cross'));

        $this->assertCount(1, $crosses, 'a pin cross must not double-fire');
        $this->assertStringContainsString('7,700 wall', $crosses->first()->sentence);
        $this->assertStringNotContainsString('put wall', $crosses->first()->sentence);
    }

    public function test_the_fullest_capture_wins_when_a_minute_has_two_sources(): void
    {
        // Same minute, two sources: the thin SmartAPI row must not shadow the full Kotak one.
        $kotak = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => '2026-07-16 09:15:00', 'future_ref' => 81480, 'atm_strike' => 81500,
            'leg_count' => 4, 'status' => 'ok', 'source' => 'kotak',
        ]);
        $kotak->strikes()->createMany([
            ['strike' => 81000, 'pe_oi' => 120000, 'ce_oi' => 40000, 'ce_ltp' => 1, 'pe_ltp' => 1, 'ce_volume' => 0, 'pe_volume' => 0],
            ['strike' => 82000, 'pe_oi' => 30000, 'ce_oi' => 110000, 'ce_ltp' => 1, 'pe_ltp' => 1, 'ce_volume' => 0, 'pe_volume' => 0],
        ]);
        $thin = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => '2026-07-16 09:15:00', 'future_ref' => 81480, 'atm_strike' => 81500,
            'leg_count' => 2, 'status' => 'ok', 'source' => 'smartapi',
        ]);
        $thin->strikes()->create(['strike' => 79000, 'pe_oi' => 999999, 'ce_oi' => 0, 'ce_ltp' => 1, 'pe_ltp' => 1, 'ce_volume' => 0, 'pe_volume' => 0]);

        $result = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16');

        $this->assertSame(1, $result->minutesObserved);
        $put = collect($result->utterances)->firstWhere('event', 'put_wall_change');
        $this->assertStringContainsString('81,000', $put->sentence, 'the full Kotak capture should drive the read, not the thin SmartAPI one');
    }
}
