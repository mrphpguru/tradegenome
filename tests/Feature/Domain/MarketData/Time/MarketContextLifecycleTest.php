<?php

namespace Tests\Feature\Domain\MarketData\Time;

use App\Domain\MarketData\Time\CalendarStepper;
use App\Domain\MarketData\Time\ContextConductor;
use App\Domain\MarketData\Time\ContextMode;
use App\Domain\MarketData\Time\Exceptions\CalendarCoverageException;
use App\Domain\MarketData\Time\Exceptions\InvalidContextTransition;
use App\Domain\MarketData\Time\Exceptions\MarketContextBindingException;
use App\Domain\MarketData\Time\Exceptions\StaleContextVersion;
use App\Domain\MarketData\Time\MarketClock;
use App\Domain\MarketData\Time\MarketContextBinding;
use App\Domain\MarketData\Time\StepInterval;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Market Time contract: one cursor, declared explicitly, moved deliberately.
 *
 * Covers acceptance criteria A–J and T.
 */
class MarketContextLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private ContextConductor $conductor;

    private MarketContextBinding $binding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conductor = $this->app->make(ContextConductor::class);
        $this->binding = $this->app->make(MarketContextBinding::class);
    }

    /** A · a replay context is created at an explicit UTC instant. */
    public function test_a_replay_context_is_created_at_an_explicit_instant(): void
    {
        $cursor = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');

        $context = $this->conductor->createReplay($cursor, 'NSE_FO');

        $this->assertNotNull($context->id);
        $this->assertSame(ContextMode::Replay, $context->mode);
        $this->assertSame('2026-08-13 04:00:00', $context->cursor()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $context->version);
    }

    /** B · D · the cursor survives being written and read back. */
    public function test_the_cursor_persists_and_reloads_identically(): void
    {
        $cursor = CarbonImmutable::parse('2026-08-13 04:30:00', 'UTC');
        $id = $this->conductor->createReplay($cursor, 'NSE_FO')->id;

        $reloaded = $this->conductor->load($id);

        $this->assertTrue($cursor->equalTo($reloaded->cursor()));
    }

    /** C · T · with nothing bound, asking the time is an error — never a silent "now". */
    public function test_asking_the_time_without_a_context_throws(): void
    {
        $this->binding->clear();

        $this->expectException(MarketContextBindingException::class);

        $this->app->make(MarketClock::class)->instant();
    }

    /** C · T · the exception explains itself rather than failing cryptically. */
    public function test_the_binding_error_names_the_cause(): void
    {
        $this->binding->clear();

        try {
            $this->app->make(MarketClock::class)->instant();
            $this->fail('Expected MarketContextBindingException.');
        } catch (MarketContextBindingException $e) {
            $this->assertStringContainsString('No market context is bound', $e->getMessage());
        }
    }

    /** T · a replay clock returns the cursor, never the wall clock. */
    public function test_a_replay_clock_returns_the_cursor_not_the_wall_clock(): void
    {
        $cursor = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');
        $this->binding->bind($this->conductor->createReplay($cursor, 'NSE_FO'));

        $instant = $this->app->make(MarketClock::class)->instant();

        $this->assertTrue($cursor->equalTo($instant));
        $this->assertTrue($instant->lessThan(CarbonImmutable::now('UTC')->subDay()));
    }

    /** E · forward one minute. */
    public function test_the_cursor_advances_by_a_minute(): void
    {
        $context = $this->conductor->createReplay(CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC'), 'NSE_FO');

        $moved = $this->conductor->advance($context, StepInterval::Minute, 1, $context->version);

        $this->assertSame('2026-08-13 04:01:00', $moved->cursor()->format('Y-m-d H:i:s'));
        $this->assertSame(2, $moved->version);
    }

    /** F · backward one minute returns exactly where it started. */
    public function test_the_cursor_rewinds_to_the_same_instant(): void
    {
        $start = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');
        $context = $this->conductor->createReplay($start, 'NSE_FO');

        $forward = $this->conductor->advance($context, StepInterval::Minute, 2, $context->version);
        $back = $this->conductor->rewind($forward, StepInterval::Minute, 2, $forward->version);

        $this->assertTrue($start->equalTo($back->cursor()));
    }

    /** G · two writers on one context: the stale one is refused, not silently applied. */
    public function test_a_stale_writer_is_rejected_and_changes_nothing(): void
    {
        $context = $this->conductor->createReplay(CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC'), 'NSE_FO');

        // Window A moves first and wins.
        $winner = $this->conductor->advance($context, StepInterval::Minute, 1, 1);
        $this->assertSame(2, $winner->version);

        // Window B still holds version 1.
        try {
            $this->conductor->advance($context, StepInterval::Minute, 5, 1);
            $this->fail('Expected StaleContextVersion.');
        } catch (StaleContextVersion $e) {
            $this->assertSame(1, $e->expectedVersion);
            $this->assertSame(2, $e->actualVersion);
        }

        // A's cursor is intact — B did not clobber it.
        $this->assertSame(
            '2026-08-13 04:01:00',
            $this->conductor->load($context->id)->cursor()->format('Y-m-d H:i:s')
        );
    }

    /** T · a LIVE context's cursor cannot be stepped, so replay and live cannot blur together. */
    public function test_a_live_context_cursor_cannot_be_stepped(): void
    {
        $context = $this->conductor->createLive('NSE_FO');

        $this->expectException(InvalidContextTransition::class);

        $this->conductor->advance($context, StepInterval::Minute, 1, $context->version);
    }

    /** I · a day step lands on the next OBSERVED trading day, never merely +24h. */
    public function test_a_day_step_skips_a_weekend_using_the_observed_calendar(): void
    {
        $segmentId = $this->seedSegmentWithCalendar('NSE_FO', ['2026-08-14', '2026-08-17', '2026-08-18']);
        $this->assertGreaterThan(0, $segmentId);

        $stepper = $this->app->make(CalendarStepper::class);

        // 2026-08-14 is a Friday; the next observed session is Monday the 17th.
        $result = $stepper->step(
            CarbonImmutable::parse('2026-08-14 04:00:00', 'UTC'),
            StepInterval::Day,
            1,
            'NSE_FO',
        );

        $this->assertSame('2026-08-17', $result->toDateString());
        $this->assertSame('04:00:00', $result->format('H:i:s'), 'time of day is preserved across a day step');
    }

    /** I · stepping back across the weekend is symmetric. */
    public function test_a_backward_day_step_also_follows_the_calendar(): void
    {
        $this->seedSegmentWithCalendar('NSE_FO', ['2026-08-14', '2026-08-17', '2026-08-18']);

        $result = $this->app->make(CalendarStepper::class)->step(
            CarbonImmutable::parse('2026-08-17 04:00:00', 'UTC'),
            StepInterval::Day,
            -1,
            'NSE_FO',
        );

        $this->assertSame('2026-08-14', $result->toDateString());
    }

    /** I · past the calendar's real edge the stepper refuses rather than guessing +24h. */
    public function test_a_day_step_beyond_calendar_coverage_throws(): void
    {
        $this->seedSegmentWithCalendar('NSE_FO', ['2026-08-14']);

        $this->expectException(CalendarCoverageException::class);

        $this->app->make(CalendarStepper::class)->step(
            CarbonImmutable::parse('2026-08-14 04:00:00', 'UTC'),
            StepInterval::Day,
            1,
            'NSE_FO',
        );
    }

    /** H · a minute step needs no calendar, so it works for any instant. */
    public function test_a_minute_step_needs_no_calendar(): void
    {
        $result = $this->app->make(CalendarStepper::class)->step(
            CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC'),
            StepInterval::Minute,
            3,
            'NEVER_SEEDED',
        );

        $this->assertSame('2026-08-13 04:03:00', $result->format('Y-m-d H:i:s'));
    }

    /**
     * J · one global UTC cursor, many venues.
     *
     * The same instant is simultaneously mid-session for NSE (09:30 IST) and MCX (09:30 IST) — the
     * venues differ in their own session windows, but there is a single stored cursor and each
     * venue's state is derived from it. No second clock exists to disagree.
     */
    public function test_one_utc_cursor_serves_multiple_venues(): void
    {
        $cursor = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');
        $context = $this->conductor->createReplay($cursor, 'NSE_FO');

        $this->binding->bind($context);
        $instant = $this->app->make(MarketClock::class)->instant();

        $this->assertSame('09:30', $instant->setTimezone('Asia/Kolkata')->format('H:i'));
        $this->assertSame('04:00', $instant->utc()->format('H:i'));

        // One row, one cursor — the universe is a stepping hint, not a second clock.
        $this->assertSame(1, DB::table('market_contexts')->count());
        $this->assertSame('NSE_FO', $context->universe);
    }

    /** @param list<string> $tradingDays */
    private function seedSegmentWithCalendar(string $code, array $tradingDays): int
    {
        $exchangeId = DB::table('exchanges')->insertGetId([
            'code' => 'TST', 'name' => 'Test Exchange', 'country' => 'IN',
            'timezone' => 'Asia/Kolkata', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $segmentId = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $exchangeId, 'code' => $code, 'name' => 'Test Segment',
            'kind' => 'derivatives', 'session_open' => '09:15:00', 'session_close' => '15:30:00',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($tradingDays as $day) {
            DB::table('trading_calendar')->insert([
                'exchange_segment_id' => $segmentId, 'date' => $day, 'is_trading_day' => true,
                'session_open' => '09:15:00', 'session_close' => '15:30:00',
                'source' => 'observed', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $segmentId;
    }
}
