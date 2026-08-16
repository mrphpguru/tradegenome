<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use App\Domain\MarketData\ControlCenter\CollectionCadence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `cadence_seconds` is authoritative at runtime.
 *
 * The scheduler's tick and a policy's declared cadence are different things; before this they were
 * the same one, so a policy asking for every five minutes was swept on every tick and its cadence
 * was decoration. These tests fix the meaning of "due" — nothing here allocates, scores, forecasts
 * or knows a provider's name.
 */
class CollectionCadenceTest extends TestCase
{
    use RefreshDatabase;

    private int $instrumentId;

    private int $secondInstrumentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instrumentId = $this->instrument('ALPHA', 'NSE:ALPHA:FUT:2026-08-25');
        $this->secondInstrumentId = $this->instrument('BETA', 'NSE:BETA:FUT:2026-08-25');

        Http::fake(['*' => Http::response(['status' => true, 'data' => []], 200)]);
    }

    /** cadence=60 → not due a moment later, due once the 60 seconds have passed. */
    public function test_a_sixty_second_policy_becomes_eligible_after_sixty_seconds(): void
    {
        $policyId = $this->policy($this->instrumentId, cadence: 60);
        $t0 = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $this->assertSame(1, $this->sweep($t0)['instruments'], 'a policy with no history runs at once');

        $this->assertSame(0, $this->sweep($t0->addSeconds(20))['instruments'], 'still inside the cadence');
        $this->assertSame(0, $this->sweep($t0->addSeconds(40))['instruments'], 'still inside the cadence');
        $this->assertSame(1, $this->sweep($t0->addSeconds(60))['instruments'], 'the cadence has elapsed');

        $this->assertSame('2026-08-06 10:01:00',
            (string) DB::table('collection_policies')->where('id', $policyId)->value('last_attempted_at'));
    }

    /**
     * cadence=300 against a scheduler that wakes every 2 minutes: swept on the third tick, not all
     * three. This is the case that made `cadence_seconds` worth enforcing.
     */
    public function test_a_five_minute_policy_is_not_fetched_on_every_scheduler_tick(): void
    {
        $this->policy($this->instrumentId, cadence: 300);
        $t0 = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $swept = 0;
        foreach (range(0, 12, 2) as $minutes) {                 // 10:00, 10:02 … 10:12 — seven ticks
            $swept += $this->sweep($t0->addMinutes($minutes))['instruments'];
        }

        // 10:00 (first ever), 10:06 and 10:12. Not the four ticks in between.
        $this->assertSame(3, $swept, 'a 5-minute cadence must not be swept every 2 minutes');
    }

    /** Two policies, two cadences, one scheduler — each becomes due on its own clock. */
    public function test_two_policies_with_different_cadences_are_independently_due(): void
    {
        $fast = $this->policy($this->instrumentId, cadence: 60);
        $slow = $this->policy($this->secondInstrumentId, cadence: 600);
        $t0 = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $this->sweep($t0);                                       // both run: neither has history

        $this->sweep($t0->addSeconds(120));                      // only the 60s policy is due

        $this->assertSame('2026-08-06 10:02:00',
            (string) DB::table('collection_policies')->where('id', $fast)->value('last_attempted_at'));
        $this->assertSame('2026-08-06 10:00:00',
            (string) DB::table('collection_policies')->where('id', $slow)->value('last_attempted_at'),
            'the 10-minute policy must not have been touched by the fast one becoming due');

        $this->sweep($t0->addSeconds(600));                       // now both

        $this->assertSame('2026-08-06 10:10:00',
            (string) DB::table('collection_policies')->where('id', $slow)->value('last_attempted_at'));
    }

    /** A policy that has never been swept must not wait out a cadence it has no history for. */
    public function test_a_newly_onboarded_policy_is_eligible_immediately(): void
    {
        $this->policy($this->instrumentId, cadence: 3600);

        $this->assertNull(DB::table('collection_policies')->value('last_attempted_at'));
        $this->assertSame(1, $this->sweep(CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC'))['instruments']);
    }

    /** Cadence decides WHEN; authorization still decides WHETHER, and it is not weakened here. */
    public function test_a_policy_that_is_not_live_is_never_swept_however_overdue(): void
    {
        $policyId = $this->policy($this->instrumentId, cadence: 60);
        DB::table('collection_policies')->where('id', $policyId)->update(['live_enabled' => false]);

        $result = $this->sweep(CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC'));

        $this->assertSame(0, $result['instruments']);
        $this->assertSame(0, $result['not_due'], 'it is not "waiting for cadence" — it is not authorised at all');
        $this->assertNull(DB::table('collection_policies')->where('id', $policyId)->value('last_attempted_at'));
        Http::assertNothingSent();
    }

    /**
     * A deliberate historical backfill is bounded by history_depth_days and maxChunks, not by the
     * live cadence — throttling an operator's backfill to one chunk per cadence would be absurd.
     */
    public function test_a_manual_backfill_is_not_blocked_by_the_live_cadence(): void
    {
        // An equity, because backfill deliberately refuses futures and options: a dated contract
        // that has not traded has no history to walk.
        $instrumentId = $this->instrument('GAMMA', 'NSE:GAMMA:EQ', kind: 'equity');
        $policyId = $this->policy($instrumentId, cadence: 3600, backfill: true);
        $t0 = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $this->sweep($t0);   // consumes the cadence window: the next live sweep is not due for an hour

        $this->assertSame(0, $this->sweep($t0->addSeconds(30))['instruments'], 'live collection is gated');

        $backfill = app(InstrumentBarSync::class)->backfill(maxChunks: 1);
        $this->assertSame(1, $backfill['instruments'], 'history must still be walkable while live is gated');

        $this->assertSame('2026-08-06 10:00:00',
            (string) DB::table('collection_policies')->where('id', $policyId)->value('last_attempted_at'),
            'backfill must not consume the live cadence window either');
    }

    /** An explicit operator run ignores the gate; a dry run never records that it happened. */
    public function test_force_overrides_the_gate_and_a_dry_run_does_not_stamp(): void
    {
        $policyId = $this->policy($this->instrumentId, cadence: 3600);
        $t0 = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $this->sweep($t0);
        $this->assertSame(1, $this->sweep($t0->addSeconds(5), force: true)['instruments']);

        app(InstrumentBarSync::class)->sync($t0->addSeconds(10), dryRun: true, force: true);
        $this->assertSame('2026-08-06 10:00:05',
            (string) DB::table('collection_policies')->where('id', $policyId)->value('last_attempted_at'),
            'a dry run must not claim the policy was collected — the stamp is still the forced run at +5s');
    }

    /** A policy declaring no cadence has no rule to enforce, so it is always due. */
    public function test_a_policy_without_a_declared_cadence_is_always_due(): void
    {
        $cadence = new CollectionCadence();
        $now = CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC');

        $this->assertTrue($cadence->isDue((object) ['cadence_seconds' => null,
            'last_attempted_at' => '2026-08-06 09:59:59'], $now));
        $this->assertTrue($cadence->isDue((object) ['cadence_seconds' => 0,
            'last_attempted_at' => '2026-08-06 09:59:59'], $now));
    }

    /**
     * A tick that fires fractionally early must not silently halve collection — the failure mode
     * where every run looks successful and there are simply fewer of them.
     */
    public function test_a_marginally_early_tick_still_counts_as_due(): void
    {
        $cadence = new CollectionCadence();
        $last = '2026-08-06 10:00:00';

        $this->assertTrue($cadence->isDue((object) ['cadence_seconds' => 60, 'last_attempted_at' => $last],
            CarbonImmutable::parse('2026-08-06 10:00:57', 'UTC')), '3s early on a 60s cadence is due');
        $this->assertFalse($cadence->isDue((object) ['cadence_seconds' => 60, 'last_attempted_at' => $last],
            CarbonImmutable::parse('2026-08-06 10:00:30', 'UTC')), 'half a cadence early is not');
    }

    /** A clock that jumps backwards must not park a policy until real time catches up. */
    public function test_a_backwards_clock_does_not_strand_a_policy(): void
    {
        $this->assertTrue((new CollectionCadence())->isDue(
            (object) ['cadence_seconds' => 60, 'last_attempted_at' => '2026-08-06 10:00:00'],
            CarbonImmutable::parse('2026-08-06 09:55:00', 'UTC'),
        ));
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /** @return array<string, int> */
    private function sweep(CarbonImmutable $asOf, bool $force = false): array
    {
        return app(InstrumentBarSync::class)->sync($asOf, false, $force);
    }

    private function instrument(string $symbol, string $canonicalKey, string $kind = 'future'): int
    {
        $id = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => null, 'exchange_segment_id' => 1,
            'kind' => $kind, 'symbol' => $symbol, 'canonical_key' => $canonicalKey,
            'expiry_date' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('instrument_capabilities')->insert(['instrument_id' => $id, 'capability' => 'bars']);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $id, 'provider' => 'smartapi', 'provider_token' => 'T'.$id,
            'provider_symbol' => $symbol, 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function policy(int $instrumentId, int $cadence, bool $backfill = false): int
    {
        return DB::table('collection_policies')->insertGetId([
            'scope_type' => 'instrument', 'scope_id' => $instrumentId, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => $cadence, 'history_depth_days' => 30,
            'provider_precedence' => json_encode(['smartapi']), 'is_prospective_only' => false,
            'is_active' => true, 'live_enabled' => true, 'backfill_enabled' => $backfill,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
