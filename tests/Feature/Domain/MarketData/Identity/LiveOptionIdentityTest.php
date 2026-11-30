<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Identity at FIRST OBSERVATION.
 *
 * Identity used to arrive from a historical scan run after the fact, so a contract captured today
 * had no instrument_id until someone remembered to re-scan — and replay, quotes and datasets had
 * nothing to join on meanwhile. These tests pin the incremental path that closes that gap, and the
 * guarantee that it can never cost us a capture.
 */
class LiveOptionIdentityTest extends TestCase
{
    use RefreshDatabase;

    private const EXPIRY = '2026-09-29';

    /** The fast path: a board already known produces no work. */
    public function test_unseen_returns_nothing_once_a_board_is_registered(): void
    {
        $contracts = $this->contracts([24000, 24050, 24100]);

        $registrar = app(OptionIdentityRegistrar::class);

        $this->assertCount(3, $registrar->unseen($contracts), 'nothing registered yet');

        $registrar->registerObservedContracts($registrar->unseen($contracts));

        $this->assertSame([], $registrar->unseen($contracts),
            'a known board must cost nothing on every subsequent capture');
    }

    /** Only the genuinely new contract is registered when a board widens. */
    public function test_only_newly_seen_contracts_are_registered(): void
    {
        $registrar = app(OptionIdentityRegistrar::class);
        $registrar->registerObservedContracts($this->contracts([24000, 24050]));

        $widened = $this->contracts([24000, 24050, 24150]);
        $new = $registrar->unseen($widened);

        $this->assertCount(1, $new);
        $this->assertSame(24150.0, (float) $new[0]->strike);

        $counts = $registrar->registerObservedContracts($new);

        $this->assertSame(2, $counts['instruments'], 'CE + PE for the one new strike');
        $this->assertSame(6, Instrument::where('kind', 'option')->count());
    }

    /** Registration through the live path is idempotent — a repeated capture changes nothing. */
    public function test_repeated_registration_is_idempotent(): void
    {
        $registrar = app(OptionIdentityRegistrar::class);
        $contracts = $this->contracts([24000]);

        $registrar->registerObservedContracts($contracts);
        $ids = Instrument::where('kind', 'option')->orderBy('id')->pluck('id')->all();

        $registrar->registerObservedContracts($contracts);

        $this->assertSame($ids, Instrument::where('kind', 'option')->orderBy('id')->pluck('id')->all());
    }

    /** The live path applies the SAME validation as the recovery scan — no second, looser door. */
    public function test_the_live_path_refuses_what_the_recovery_scan_refuses(): void
    {
        $registrar = app(OptionIdentityRegistrar::class);

        $counts = $registrar->registerObservedContracts([
            (object) ['exchange' => 'nse_fo', 'underlying' => 'NIFTY', 'expiry_date' => self::EXPIRY, 'strike' => 24000],
            (object) ['exchange' => 'nse_fo', 'underlying' => 'NIFTY', 'expiry_date' => self::EXPIRY, 'strike' => 0],
            (object) ['exchange' => 'nse_fo', 'underlying' => 'NIFTY', 'expiry_date' => now()->addYears(10)->toDateString(), 'strike' => 24000],
        ]);

        $this->assertSame(2, $counts['instruments'], 'only the valid contract');
        $this->assertSame(1, $counts['invalid_strike']);
        $this->assertSame(1, $counts['beyond_horizon']);
    }

    /** Identity must never enable collection — the live path has the same rule as the scan. */
    public function test_live_registration_creates_no_collection_policy(): void
    {
        $before = DB::table('collection_policies')->count();

        app(OptionIdentityRegistrar::class)->registerObservedContracts($this->contracts([24000]));

        $this->assertSame($before, DB::table('collection_policies')->count());
        $this->assertGreaterThan(0, Instrument::where('kind', 'option')->count());
    }

    /**
     * The load-bearing guarantee: option data is non-backfillable and identity is fully
     * recoverable, so if the two ever conflict the capture must win.
     */
    public function test_a_failing_registrar_never_costs_a_capture(): void
    {
        // Break the identity plane for real rather than mocking a failure: the registrar's first
        // act is an indexed lookup against `instruments`, so removing it reproduces the outage
        // faithfully, including the exception type.
        \Illuminate\Support\Facades\Schema::drop('instruments');

        $service = app(\App\Domain\MarketData\Services\OptionChainCaptureService::class);

        $chain = new \App\Domain\MarketData\DTOs\CapturedChain(
            underlying: 'NIFTY', segment: 'nse_fo', expiry: self::EXPIRY,
            futureRef: 24000.0, futureOi: 100, atm: 24000.0,
            rows: [['strike' => 24000.0, 'ce_oi' => 1, 'ce_ltp' => 10.0, 'ce_volume' => 1,
                'pe_oi' => 1, 'pe_ltp' => 9.0, 'pe_volume' => 1]],
            quotedLegs: 2, status: 'ok',
        );

        $method = new \ReflectionMethod($service, 'persist');
        $method->setAccessible(true);
        $capture = $method->invoke($service, $chain, 'kotak', \Carbon\CarbonImmutable::now());

        $this->assertNotNull($capture->id, 'the capture survived a broken identity plane');
        $this->assertSame(1, OptionChainCapture::count());
        $this->assertSame(1, DB::table('option_chain_strikes')->where('capture_id', $capture->id)->count());
    }

    /**
     * T40, 30 Nov 2026: registering a whole new board inside the capture held hundreds of row locks, overran the
     * run, and two runs deadlocked. The capture now only checks and queues; it writes no identity itself.
     */
    public function test_a_new_board_is_queued_for_registration_never_registered_inside_the_capture(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $capture = $this->persistChain([24000.0, 24050.0, 24100.0]);

        $this->assertNotNull($capture->id);
        $this->assertSame(0, Instrument::where('kind', 'option')->count(), 'no identity written by the capture run');
        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Domain\MarketData\Jobs\RegisterObservedOptionIdentitiesJob::class,
            fn ($job) => $job->underlying === 'NIFTY' && $job->expiry === self::EXPIRY && count($job->strikes) === 3,
        );
    }

    /** A known board queues nothing, so the steady state costs one lookup per capture. */
    public function test_a_known_board_queues_nothing(): void
    {
        app(OptionIdentityRegistrar::class)->registerObservedContracts($this->contracts([24000]));
        \Illuminate\Support\Facades\Queue::fake();

        $this->persistChain([24000.0]);

        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    /** The job registers the board in small batches; one registration per (underlying, expiry) at a time. */
    public function test_the_job_registers_a_large_board_in_batches_and_is_unique_per_board(): void
    {
        $strikes = range(20000, 20000 + 50 * 44, 50);   // 45 strikes → 3 batches
        $job = new \App\Domain\MarketData\Jobs\RegisterObservedOptionIdentitiesJob('nse_fo', 'NIFTY', self::EXPIRY, $strikes);

        $this->assertSame('NIFTY|'.self::EXPIRY, $job->uniqueId());
        app()->call([$job, 'handle']);

        $this->assertSame(90, Instrument::where('kind', 'option')->count(), 'CE + PE for every strike');
        app()->call([$job, 'handle']);   // a repeat changes nothing
        $this->assertSame(90, Instrument::where('kind', 'option')->count());
    }

    /** @param list<float> $strikes */
    private function persistChain(array $strikes): OptionChainCapture
    {
        $chain = new \App\Domain\MarketData\DTOs\CapturedChain(
            underlying: 'NIFTY', segment: 'nse_fo', expiry: self::EXPIRY,
            futureRef: 24000.0, futureOi: 100, atm: 24000.0,
            rows: array_map(fn ($s) => ['strike' => $s, 'ce_oi' => 1, 'ce_ltp' => 10.0, 'ce_volume' => 1,
                'pe_oi' => 1, 'pe_ltp' => 9.0, 'pe_volume' => 1], $strikes),
            quotedLegs: 2 * count($strikes), status: 'ok',
        );
        $service = app(\App\Domain\MarketData\Services\OptionChainCaptureService::class);
        $method = new \ReflectionMethod($service, 'persist');

        return $method->invoke($service, $chain, 'kotak', \Carbon\CarbonImmutable::now()->startOfMinute());
    }

    /** @param list<float|int> $strikes @return list<object> */
    private function contracts(array $strikes): array
    {
        return array_map(fn ($strike) => (object) [
            'exchange' => 'nse_fo', 'underlying' => 'NIFTY',
            'expiry_date' => self::EXPIRY, 'strike' => $strike,
        ], $strikes);
    }
}
