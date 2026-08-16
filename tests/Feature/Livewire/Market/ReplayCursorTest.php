<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Time\ContextMode;
use App\Domain\MarketData\Time\MarketContextBinding;
use App\Domain\MarketData\Time\Models\MarketContext;
use App\Livewire\Market\ReplayCursor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * Context survival across the HTTP boundary.
 *
 * Livewire posts updates to /livewire/update with no page query string, so a replay held only in
 * the URL would silently revert to LIVE on the first click or poll. These tests exist because that
 * failure would be invisible: the page would keep looking like a replay while showing live data.
 *
 * Covers acceptance criteria P, Q, R and T.
 */
class ReplayCursorTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $instrumentId = $this->seedCanonicalInstrument('NIFTY')->id;
        $base = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');

        for ($i = 0; $i < 10; $i++) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $instrumentId, 'granularity' => 'm1',
                'ts_utc' => $base->addMinutes($i)->format('Y-m-d H:i:s'),
                'open' => 24000, 'high' => 24010, 'low' => 23990, 'close' => 24005,
                'volume' => 1000, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** A context is created from IST input and stored as UTC. */
    public function test_creating_a_context_stores_a_utc_cursor(): void
    {
        Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext')
            ->assertSet('contextId', fn ($id) => $id !== null);

        $context = MarketContext::firstOrFail();

        $this->assertSame(ContextMode::Replay, $context->mode);
        // 09:35 IST is 04:05 UTC — one cursor, stored in one timezone.
        $this->assertSame('2026-08-13 04:05:00', $context->cursor()->format('Y-m-d H:i:s'));
    }

    /** P · a Livewire interaction re-binds the context instead of dropping to LIVE. */
    public function test_a_livewire_interaction_preserves_the_replay_context(): void
    {
        $component = Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext');

        $component->call('stepMinutes', 1);

        $context = MarketContext::firstOrFail();
        $this->assertSame('2026-08-13 04:06:00', $context->cursor()->format('Y-m-d H:i:s'));

        // The decisive part: after the interaction the request is still bound to REPLAY.
        $bound = $this->app->make(MarketContextBinding::class)->currentOrNull();
        $this->assertNotNull($bound);
        $this->assertSame(ContextMode::Replay, $bound->mode, 'a Livewire update silently reverted to LIVE');
    }

    /** Q · wire:poll must not quietly turn a replay into a live view. */
    public function test_polling_preserves_the_replay_context(): void
    {
        $component = Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext');

        $cursorBefore = MarketContext::firstOrFail()->cursor();

        $component->call('tick');

        $bound = $this->app->make(MarketContextBinding::class)->currentOrNull();
        $this->assertSame(ContextMode::Replay, $bound?->mode, 'wire:poll dropped the replay context');
        $this->assertTrue($cursorBefore->equalTo(MarketContext::firstOrFail()->cursor()), 'a poll moved the cursor');
    }

    /** R · a fresh mount carrying the id — what a browser refresh does — restores the same cursor. */
    public function test_a_refresh_restores_the_same_cursor(): void
    {
        $created = Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext');

        $contextId = $created->get('contextId');

        // A refresh is a brand-new component instance hydrated from the URL parameter.
        $refreshed = Livewire::withQueryParams(['context' => $contextId])->test(ReplayCursor::class);

        $refreshed->assertSet('contextId', $contextId);

        $bound = $this->app->make(MarketContextBinding::class)->currentOrNull();
        $this->assertSame(ContextMode::Replay, $bound?->mode);
        $this->assertSame('2026-08-13 04:05:00', $bound->cursor()->format('Y-m-d H:i:s'));
    }

    /** R · stepping forward then back returns the identical cursor, through the UI. */
    public function test_stepping_forward_and_back_returns_to_the_same_instant(): void
    {
        $component = Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext');

        $start = MarketContext::firstOrFail()->cursor();

        $component->call('stepMinutes', 1)->call('stepMinutes', 1)->call('stepMinutes', -2);

        $this->assertTrue($start->equalTo(MarketContext::firstOrFail()->cursor()));
    }

    /** O · driving the whole surface still contacts no provider. */
    public function test_the_replay_surface_contacts_no_provider(): void
    {
        Livewire::test(ReplayCursor::class)
            ->set('date', '2026-08-13')
            ->set('time', '09:35')
            ->call('createContext')
            ->call('stepMinutes', 1)
            ->call('tick');

        Http::assertNothingSent();
    }
}
