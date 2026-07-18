<?php

namespace Tests\Feature\Domain\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OiMigrationProjector;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OiMigrationProjectorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Persist one captured minute of a SENSEX call-side chain.
     *
     * @param  array<int, int>  $ce  strike => CE OI
     */
    private function minute(string $time, array $ce): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => "2026-07-16 {$time}", 'future_ref' => 79000, 'atm_strike' => 79000,
            'leg_count' => count($ce) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ($ce as $strike => $oi) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $oi, 'pe_oi' => 0,
                'ce_ltp' => 10, 'pe_ltp' => 10, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }

    /**
     * Call writers bleed out of 78000 and pile into 80000; 80500 is fresh writing that appears late.
     * Times are stored UTC so their IST wall-clock is 14:30 → 14:47 (the projector labels in IST).
     */
    private function seedRollUp(): void
    {
        $this->minute('09:00:00', [80000 => 440000, 78000 => 1180000, 79000 => 750000, 79500 => 660000]);   // 14:30 IST
        $this->minute('09:05:00', [80000 => 480000, 78000 => 1090000, 79000 => 740000, 79500 => 690000]);   // 14:35
        $this->minute('09:10:00', [80000 => 600000, 78000 => 900000, 79000 => 730000, 79500 => 720000]);    // 14:40
        $this->minute('09:15:00', [80000 => 830000, 78000 => 710000, 79000 => 720000, 79500 => 760000, 80500 => 320000]);   // 14:45
        $this->minute('09:17:00', [80000 => 960000, 78000 => 590000, 79000 => 720000, 79500 => 780000, 80500 => 610000]);   // 14:47
    }

    private function rowFor(array $rows, string $strike)
    {
        foreach ($rows as $r) {
            if ($r->strike === $strike) {
                return $r;
            }
        }

        return null;
    }

    public function test_summary_names_the_build_unwind_and_destination(): void
    {
        $this->seedRollUp();

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');

        $this->assertTrue($view->hasData);
        $this->assertNotNull($view->call);
        $this->assertNull($view->put);   // no PE OI seeded

        $s = $view->call->summary;
        // 80500 is fresh writing from zero (+6.1L) — the largest single build by absolute OI gain.
        $this->assertSame('80,500', $s['build']['strike']);
        $this->assertSame('+6.1L', $s['build']['delta']);
        $this->assertSame('78,000', $s['unwind']['strike']);
        $this->assertSame('−5.9L', $s['unwind']['delta']);
        // Destination = where capital now concentrates (Rank 1), and the rotation points at it.
        $this->assertSame('80,000', $s['dest']['strike']);
        $this->assertSame('78,000', $s['move']['from']);
        $this->assertSame('80,000', $s['move']['to']);
    }

    public function test_rows_are_top_five_ranked_by_current_standing(): void
    {
        $this->seedRollUp();

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');
        $rows = $view->call->rows;

        $this->assertCount(5, $rows);
        $this->assertSame(1, $rows[0]->rank);
        $this->assertSame('80,000', $rows[0]->strike);
        $this->assertSame('dest', $rows[0]->tag);
    }

    public function test_it_tracks_rank_climbs_collapses_and_fresh_entrants(): void
    {
        $this->seedRollUp();

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');
        $rows = $view->call->rows;

        // 80000 climbed from Rank 4 to Rank 1.
        $dest = $this->rowFor($rows, '80,000');
        $this->assertSame('up', $dest->drankKind);
        $this->assertSame(3, $dest->drankN);

        // 78000 collapsed from Rank 1 and is the abandoned strike.
        $left = $this->rowFor($rows, '78,000');
        $this->assertSame('left', $left->tag);
        $this->assertSame('down', $left->drankKind);
        $this->assertSame('r', $left->dcls);

        // 80500 only appeared mid-window — fresh writing, not a roll.
        $fresh = $this->rowFor($rows, '80,500');
        $this->assertSame('new', $fresh->drankKind);
        $this->assertSame('new', $fresh->tag);
        $this->assertTrue($fresh->sinceFresh);
        $this->assertStringContainsString('Fresh writing', $fresh->infer);
    }

    public function test_a_two_rank_jump_in_one_interval_reads_as_sudden(): void
    {
        $this->seedRollUp();

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');

        $this->assertSame('Sudden', $view->call->summary['speed']['label']);
    }

    public function test_it_shows_strike_distance_from_the_future_price(): void
    {
        $this->seedRollUp();   // future_ref = 79000, strike step = 500

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');

        $this->assertSame('79,000', $view->future);
        $dest = $this->rowFor($view->call->rows, '80,000');
        $this->assertSame('+1,000', $dest->distance);
        $this->assertStringContainsString('2', $dest->distanceSteps);   // 2 strikes above
    }

    public function test_it_reports_how_long_a_rank_has_held(): void
    {
        $this->seedRollUp();   // 80000 takes Rank 1 at 14:45, held through 14:47

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');

        $dest = $this->rowFor($view->call->rows, '80,000');
        $this->assertSame('2m', $dest->rankHeld);
    }

    public function test_a_custom_window_narrows_the_checkpoints(): void
    {
        $this->seedRollUp();   // minutes at 14:30/35/40/45/47

        $full = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16', null);
        $this->assertCount(5, $full->cols);

        $custom = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16', null, '14:40', '14:47');
        $this->assertCount(3, $custom->cols);   // 14:40, 14:45, 14:47
    }

    public function test_a_dense_window_is_divided_into_five_time_slices(): void
    {
        // 11 captured minutes over half an hour → exactly 5 evenly-spread columns.
        for ($i = 0; $i < 11; $i++) {
            $m = str_pad((string) ($i * 3), 2, '0', STR_PAD_LEFT);
            $this->minute("09:{$m}:00", [80000 => 400000 + $i * 10000, 78000 => 900000 - $i * 20000, 79000 => 500000]);
        }

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16', null);

        $this->assertCount(5, $view->cols);
        $this->assertTrue($view->cols[4]['isNow']);
    }

    public function test_a_relative_preset_longer_than_the_data_notes_the_span(): void
    {
        $this->seedRollUp();   // ~17 min of data

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16', 120);

        $this->assertNotNull($view->windowNote);
        $this->assertStringContainsString('captured', $view->windowNote);
    }

    private function dayClose(string $date, string $time, array $ce): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => "{$date} {$time}", 'future_ref' => 79000, 'atm_strike' => 79000,
            'leg_count' => count($ce) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ($ce as $strike => $oi) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $oi, 'pe_oi' => 0,
                'ce_ltp' => 10, 'pe_ltp' => 10, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }

    public function test_a_multi_day_custom_range_uses_daily_closes(): void
    {
        // Three days of the same expiry; each day has an early + a close capture.
        foreach (['2026-07-14', '2026-07-15', '2026-07-16'] as $i => $d) {
            $this->dayClose($d, '06:00:00', [80000 => 100000, 78000 => 900000]);            // early
            $this->dayClose($d, '10:00:00', [80000 => 100000 + $i * 300000, 78000 => 900000]); // close — 80000 builds day over day
        }

        $view = (new OiMigrationProjector)->project(
            'SENSEX', '2026-07-16', '2026-07-16', null, '2026-07-14T09:00', '2026-07-16T15:30'
        );

        $this->assertSame('daily', $view->mode);
        $this->assertCount(3, $view->cols);                       // one column per day (the close)
        $this->assertStringContainsString('Jul', $view->cols[0]['label']);
        $this->assertStringContainsString('expiry only', $view->windowNote);
        // 80000 built across the three daily closes → it is the largest build.
        $this->assertSame('80,000', $view->call->summary['build']['strike']);
    }

    public function test_a_session_with_one_minute_has_no_migration(): void
    {
        $this->minute('14:47:00', [80000 => 960000, 78000 => 590000]);

        $view = (new OiMigrationProjector)->project('SENSEX', '2026-07-16', '2026-07-16');

        $this->assertFalse($view->hasData);
        $this->assertNotNull($view->emptyReason);
    }
}
