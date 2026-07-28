<?php

namespace Tests\Feature\Livewire\Admin;

use App\Livewire\Admin\MarketDataControlCenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Control Center slice B — the write pipeline as an operator experiences it:
 * propose → estimate → confirm → audit → apply. Nothing is written until confirm.
 */
class ControlCenterWriteFlowTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->create(['is_super_admin' => true]);

        $venue = DB::table('exchanges')->insertGetId([
            'code' => 'NSE', 'name' => 'NSE', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $schedule = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $venue, 'code' => 'NSE_FO', 'name' => 'NSE F&O', 'kind' => 'derivatives',
            'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $asset = DB::table('underlyings')->insertGetId([
            'symbol' => 'NIFTY', 'name' => 'NIFTY 50', 'asset_class' => 'index_basket',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->productId = DB::table('products')->insertGetId([
            'exchange_id' => $venue, 'underlying_id' => $asset, 'exchange_segment_id' => $schedule,
            'code' => 'NIFTY_FUT', 'name' => 'NIFTY 50 Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('instruments')->insert([
            'underlying_id' => $asset, 'product_id' => $this->productId, 'exchange_segment_id' => $schedule,
            'kind' => 'future', 'symbol' => 'N1', 'canonical_key' => 'NSE:NIFTY:FUT:2026-07-28',
            'expiry_date' => '2026-07-28', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('provider_capabilities')->insert([
            'provider' => 'smartapi', 'venue_code' => '*', 'fact_type' => 'quotes',
            'is_supported' => true, 'is_verified' => true, 'notes' => null, 'max_history_days' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $this->productId, 'fact_type' => 'quotes',
            'granularity' => null, 'cadence_seconds' => 60, 'history_depth_days' => null,
            'retention_days' => null, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'live_enabled' => true,
            'backfill_enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function page()
    {
        return Livewire::actingAs($this->operator)->test(MarketDataControlCenter::class);
    }

    /** Proposing shows the consequence and writes nothing — the operator can walk away. */
    public function test_proposing_shows_impact_without_writing(): void
    {
        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', false)
            ->assertSet('proposal.requires_typed', true)
            ->assertSee('Impact preview')
            ->assertSee('Permanent data loss');

        $this->assertTrue((bool) DB::table('collection_policies')->value('is_active'));
        $this->assertSame(0, DB::table('policy_changes')->count());
    }

    public function test_discarding_a_proposal_leaves_no_trace(): void
    {
        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', false)
            ->call('discardProposal')
            ->assertSet('proposal', null);

        $this->assertTrue((bool) DB::table('collection_policies')->value('is_active'));
        $this->assertSame(0, DB::table('policy_changes')->count());
    }

    /** The irreversibility gate must actually stop the write, not merely display a warning. */
    public function test_confirming_without_the_typed_name_is_refused(): void
    {
        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', false)
            ->call('confirm')
            ->assertHasErrors('confirmName');

        $this->assertTrue((bool) DB::table('collection_policies')->value('is_active'), 'still collecting');
        $this->assertSame(0, DB::table('policy_changes')->count());
    }

    public function test_the_wrong_name_is_refused(): void
    {
        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', false)
            ->set('confirmName', 'NIFTY')          // close, but not the scope label
            ->call('confirm')
            ->assertHasErrors('confirmName');

        $this->assertTrue((bool) DB::table('collection_policies')->value('is_active'));
    }

    public function test_the_exact_name_applies_and_audits(): void
    {
        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', false)
            ->set('confirmName', 'NIFTY 50 Futures')
            ->set('changeReason', 'reducing spend')
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertSet('proposal', null);

        $this->assertFalse((bool) DB::table('collection_policies')->value('is_active'));

        $audit = DB::table('policy_changes')->first();
        $this->assertNotNull($audit);
        $this->assertSame('reducing spend', $audit->reason);
        $this->assertSame($this->operator->id, (int) $audit->applied_by);
    }

    /** Enabling destroys nothing, so it must NOT be gated — friction only where it is warranted. */
    public function test_enabling_needs_no_typed_confirmation(): void
    {
        DB::table('collection_policies')->update(['is_active' => false]);

        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', true)
            ->assertSet('proposal.requires_typed', false)
            ->call('confirm')
            ->assertHasNoErrors();

        $this->assertTrue((bool) DB::table('collection_policies')->value('is_active'));
    }

    /** The trail is append-only: reverting adds an entry rather than erasing one. */
    public function test_reverting_from_the_trail_restores_and_records(): void
    {
        DB::table('collection_policies')->update(['is_active' => false]);

        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', true)
            ->call('confirm');

        $changeId = (int) DB::table('policy_changes')->value('id');

        $this->page()->call('revertChange', $changeId);

        $this->assertFalse((bool) DB::table('collection_policies')->value('is_active'), 'back to disabled');
        $this->assertSame(2, DB::table('policy_changes')->count(), 'revert is its own entry');
        $this->assertNotNull(DB::table('policy_changes')->find($changeId)->reverted_at);
    }

    /**
     * The proposal is recomputed at confirm time. If the world moved after it was rendered, the
     * operator must not be able to apply a stale estimate.
     */
    public function test_a_proposal_that_has_become_a_no_op_is_discarded_not_applied(): void
    {
        $page = $this->page()->call('proposeToggle', 'product', $this->productId, 'quotes', false);

        // Someone else disables it in the meantime.
        DB::table('collection_policies')->update(['is_active' => false]);

        $page->set('confirmName', 'NIFTY 50 Futures')->call('confirm')->assertSet('proposal', null);

        $this->assertSame(0, DB::table('policy_changes')->count(), 'nothing to apply, nothing recorded');
    }

    public function test_the_audit_trail_is_visible_on_the_page(): void
    {
        DB::table('collection_policies')->update(['is_active' => false]);

        $this->page()
            ->call('proposeToggle', 'product', $this->productId, 'quotes', true)
            ->call('confirm')
            ->assertSee('Recent changes')
            ->assertSee('enable quotes');
    }
}
