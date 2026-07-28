<?php

namespace Tests\Feature\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\ControlCenter\CollectionPolicyWriter;
use App\Domain\MarketData\ControlCenter\PolicyWarning;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Control Center slice B — the write pipeline
 * (docs/api-work/MARKET_DATA_CONTROL_CENTER.md §9).
 *
 * The behaviour under test is not "can it save" but "can it refuse, explain, record and undo".
 */
class CollectionPolicyWriterTest extends TestCase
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

        foreach (['2026-07-28', '2026-08-25'] as $expiry) {
            DB::table('instruments')->insert([
                'underlying_id' => $asset, 'product_id' => $this->productId, 'exchange_segment_id' => $schedule,
                'kind' => 'future', 'symbol' => 'N'.$expiry, 'canonical_key' => 'NSE:NIFTY:FUT:'.$expiry,
                'expiry_date' => $expiry, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('provider_capabilities')->insert([
            ['provider' => 'smartapi', 'venue_code' => '*', 'fact_type' => 'bars', 'is_supported' => true, 'is_verified' => true, 'notes' => null, 'max_history_days' => null, 'created_at' => now(), 'updated_at' => now()],
            ['provider' => 'smartapi', 'venue_code' => '*', 'fact_type' => 'quotes', 'is_supported' => true, 'is_verified' => true, 'notes' => null, 'max_history_days' => null, 'created_at' => now(), 'updated_at' => now()],
            ['provider' => 'kotak', 'venue_code' => '*', 'fact_type' => 'bars', 'is_supported' => false, 'is_verified' => true, 'notes' => 'no historical endpoint', 'max_history_days' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->policy('bars', '1m', true);
        $this->policy('quotes', null, true);
    }

    private function policy(string $factType, ?string $granularity, bool $active): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $this->productId,
            'fact_type' => $factType, 'granularity' => $granularity,
            'cadence_seconds' => 60, 'history_depth_days' => null, 'retention_days' => null,
            'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => $factType !== 'bars',
            'is_active' => $active, 'live_enabled' => true, 'backfill_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function writer(): CollectionPolicyWriter
    {
        return app(CollectionPolicyWriter::class);
    }

    /** Proposing must compute the consequences without touching anything. */
    public function test_proposing_writes_nothing(): void
    {
        $before = DB::table('collection_policies')->get()->toJson();

        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => false]]);

        $this->assertNotEmpty($set->changes);
        $this->assertSame($before, DB::table('collection_policies')->get()->toJson());
        $this->assertSame(0, DB::table('policy_changes')->count());
    }

    public function test_it_estimates_the_delta_not_just_the_total(): void
    {
        // 2 contracts × 375 min × 60s = 750 rows/day each for bars and quotes.
        $set = $this->writer()->propose('product', $this->productId, ['quotes' => ['is_active' => false]]);

        $this->assertSame(1500, $set->rowsBefore);
        $this->assertSame(750, $set->rowsAfter);
        $this->assertSame(-750, $set->rowsDelta());
        $this->assertSame(-50, $set->percentDelta());
    }

    /**
     * The asymmetry that matters: turning a prospective-only fact OFF forfeits data permanently,
     * so it is gated. Turning it ON destroys nothing, so it is not.
     */
    public function test_disabling_a_prospective_fact_requires_typed_confirmation(): void
    {
        $off = $this->writer()->propose('product', $this->productId, ['quotes' => ['is_active' => false]]);
        $this->assertTrue($off->requiresTypedConfirmation());

        DB::table('collection_policies')->where('fact_type', 'quotes')->update(['is_active' => false]);

        $on = $this->writer()->propose('product', $this->productId, ['quotes' => ['is_active' => true]]);
        $this->assertFalse($on->requiresTypedConfirmation(), 'enabling destroys nothing — no gate');
    }

    public function test_disabling_bars_is_not_gated_because_bars_can_be_backfilled(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => false]]);

        $this->assertFalse($set->requiresTypedConfirmation());
    }

    /** A configuration that cannot possibly work is blocked, not merely warned about. */
    public function test_a_provider_that_cannot_serve_the_fact_blocks_the_change(): void
    {
        $set = $this->writer()->propose('product', $this->productId, [
            'bars' => ['is_active' => true, 'provider_precedence' => ['kotak']],
        ]);

        $this->assertTrue($set->isBlocked());
        $this->assertSame(PolicyWarning::BLOCKING, $set->warnings[0]->level);

        $this->expectException(\RuntimeException::class);
        $this->writer()->apply($set, $this->operator->id);
    }

    /** A capable provider later in the list is a warning, not a block — it will still work. */
    public function test_a_partially_capable_precedence_warns_but_applies(): void
    {
        $set = $this->writer()->propose('product', $this->productId, [
            'bars' => ['is_active' => true, 'provider_precedence' => ['kotak', 'smartapi']],
        ]);

        $this->assertFalse($set->isBlocked());
        $this->assertSame(PolicyWarning::ADVISORY, $set->warnings[0]->level);
    }

    /** The policy write and its audit row must be one transaction — an unaudited change is impossible. */
    public function test_applying_writes_the_policy_and_its_audit_together(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => false]]);
        $changeId = $this->writer()->apply($set, $this->operator->id, 'testing');

        $this->assertFalse((bool) DB::table('collection_policies')->where('fact_type', 'bars')->value('is_active'));

        $audit = DB::table('policy_changes')->find($changeId);
        $this->assertSame($this->operator->id, (int) $audit->applied_by);
        $this->assertSame('testing', $audit->reason);
        $this->assertSame(1500, (int) $audit->rows_before);
        $this->assertSame(750, (int) $audit->rows_after);
    }

    /** The estimate the operator was SHOWN is recorded, which is what makes a bad call reviewable. */
    public function test_the_audit_records_the_warnings_the_operator_saw(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['quotes' => ['is_active' => false]]);
        $changeId = $this->writer()->apply($set, $this->operator->id);

        $warnings = json_decode(DB::table('policy_changes')->find($changeId)->warnings, true);

        $this->assertNotEmpty($warnings);
        $this->assertSame(PolicyWarning::IRREVERSIBLE, $warnings[0]['level']);
    }

    /** Revert restores the previous state as a NEW entry — the trail is append-only. */
    public function test_revert_restores_state_and_is_itself_audited(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => false]]);
        $changeId = $this->writer()->apply($set, $this->operator->id);

        $revertId = $this->writer()->revert($changeId, $this->operator->id);

        $this->assertTrue((bool) DB::table('collection_policies')->where('fact_type', 'bars')->value('is_active'));

        // The original is marked, not deleted: "who turned this off" must survive turning it back on.
        $original = DB::table('policy_changes')->find($changeId);
        $this->assertNotNull($original);
        $this->assertNotNull($original->reverted_at);
        $this->assertSame($revertId, (int) $original->reverted_by_change_id);
        $this->assertSame(2, DB::table('policy_changes')->count());
    }

    public function test_a_change_cannot_be_reverted_twice(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => false]]);
        $changeId = $this->writer()->apply($set, $this->operator->id);
        $this->writer()->revert($changeId, $this->operator->id);

        $this->expectException(\InvalidArgumentException::class);
        $this->writer()->revert($changeId, $this->operator->id);
    }

    public function test_a_no_op_proposal_is_empty_and_cannot_be_applied(): void
    {
        $set = $this->writer()->propose('product', $this->productId, ['bars' => ['is_active' => true]]);

        $this->assertTrue($set->isEmpty());

        $this->expectException(\InvalidArgumentException::class);
        $this->writer()->apply($set, $this->operator->id);
    }

    /** Breaching the platform budget requires acknowledgement, and the warning says by how much. */
    public function test_a_budget_breach_is_flagged(): void
    {
        config(['marketdata.control_center.daily_row_budget' => 100]);

        $set = $this->writer()->propose('product', $this->productId, [
            'bars' => ['is_active' => true, 'cadence_seconds' => 1],
        ]);

        $this->assertTrue($set->requiresBudgetAcknowledgement());
    }
}
