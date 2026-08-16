<?php

namespace Tests\Feature\Domain\MarketData\Time;

use App\Domain\MarketData\Chart\Query\ChartReadModel;
use App\Domain\MarketData\Time\ContextConductor;
use App\Domain\MarketData\Time\MarketContextBinding;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * The two properties that make a replay trustworthy: nothing after the cursor is visible, and no
 * live provider is consulted.
 *
 * Covers acceptance criteria K, N, O, R and S.
 */
class ReplayIsolationTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private int $instrumentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instrumentId = $this->seedNiftyWithMinuteBars();
    }

    /** O · a replay chart read makes zero outbound HTTP calls. */
    public function test_a_replay_chart_read_contacts_no_provider(): void
    {
        // Any outbound call at all fails the test — this is stricter than asserting a specific
        // host, because "which broker" is exactly the detail replay must not depend on.
        Http::preventStrayRequests();
        Http::fake();

        $this->bindReplayAt('2026-08-13 04:05:00');

        $read = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1');

        Http::assertNothingSent();
        $this->assertTrue($read->hasData, 'replay chart should render from canonical bars');
    }

    /** K · R · bars after the cursor are invisible, and moving the cursor changes what is visible. */
    public function test_the_cursor_bounds_which_bars_are_visible(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->bindReplayAt('2026-08-13 04:05:00');
        $atFive = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1');
        $lastAtFive = $atFive->lastBarTime;

        $this->refreshApplicationScopes();
        $this->bindReplayAt('2026-08-13 04:07:00');
        $atSeven = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1');

        $this->assertGreaterThan(count($atFive->bars), count($atSeven->bars), 'a later cursor sees more bars');
        $this->assertGreaterThan($lastAtFive, $atSeven->lastBarTime, 'the last visible bar moves with the cursor');

        // The decisive assertion: at 04:05 nothing stamped later is present.
        $cutoff = CarbonImmutable::parse('2026-08-13 04:05:00', 'UTC')->getTimestamp();
        foreach ($atFive->bars as $bar) {
            $this->assertLessThanOrEqual($cutoff, $bar['time'], 'a bar after the cursor leaked into the replay');
        }
    }

    /** S · the same cursor asked twice gives byte-identical answers. */
    public function test_the_same_cursor_is_deterministic(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->bindReplayAt('2026-08-13 04:06:00');
        $first = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1')->bars;

        $this->refreshApplicationScopes();
        $this->bindReplayAt('2026-08-13 04:06:00');
        $second = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1')->bars;

        $this->assertSame($first, $second);
    }

    /** R · rewinding returns exactly the earlier state, not an approximation of it. */
    public function test_rewinding_restores_the_identical_earlier_state(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->bindReplayAt('2026-08-13 04:05:00');
        $before = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1')->bars;

        $this->refreshApplicationScopes();
        $this->bindReplayAt('2026-08-13 04:08:00');
        $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1');

        $this->refreshApplicationScopes();
        $this->bindReplayAt('2026-08-13 04:05:00');
        $after = $this->app->make(ChartReadModel::class)->for('NIFTY', 'm1')->bars;

        $this->assertSame($before, $after);
    }

    /** The scoped read models memoize per request; drop them so each cursor is a fresh read. */
    private function refreshApplicationScopes(): void
    {
        $this->app->forgetScopedInstances();
    }

    private function bindReplayAt(string $utc): void
    {
        $context = $this->app->make(ContextConductor::class)
            ->createReplay(CarbonImmutable::parse($utc, 'UTC'), 'NSE_FO');

        $this->app->make(MarketContextBinding::class)->bind($context);
    }

    /** Ten one-minute NIFTY bars from 04:00 to 04:09 UTC on 2026-08-13. */
    private function seedNiftyWithMinuteBars(): int
    {
        $instrumentId = $this->seedCanonicalInstrument('NIFTY')->id;

        $base = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');

        for ($i = 0; $i < 10; $i++) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $instrumentId,
                'granularity' => 'm1',
                'ts_utc' => $base->addMinutes($i)->format('Y-m-d H:i:s'),
                'open' => 24000 + $i, 'high' => 24010 + $i, 'low' => 23990 + $i, 'close' => 24005 + $i,
                'volume' => 1000 + $i, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $instrumentId;
    }
}
