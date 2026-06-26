<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Actions\StampEntryStructureAction;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\MarketData\Services\ArchetypeRegistry;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StampEntryStructureActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Structure strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);

        // The resolver turns the bare commodity symbol into its front-month future row.
        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'MCX', 'instrument_token' => '111',
            'symbol' => 'NATURALGAS25JUN26FUT', 'name' => 'NATURALGAS', 'instrument_type' => 'FUTCOM',
            'expiry_date' => '2026-06-25', 'is_active' => true,
        ]);
    }

    public function test_stamps_entry_structure_from_nearest_capture_at_or_before_entry(): void
    {
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        $stamp = app(StampEntryStructureAction::class)->execute($execution);

        $this->assertNotNull($stamp);
        $execution->refresh();
        $this->assertContains($execution->entry_archetype, ArchetypeRegistry::REGISTERED_IDS);
        $this->assertSame('reg-v1', $execution->entry_archetype_version);
        $this->assertSame('240.0000', $execution->entry_support);    // put wall
        $this->assertSame('260.0000', $execution->entry_resistance); // call wall
        $this->assertSame(4, $execution->entry_dte);                 // 2026-06-12 → 2026-06-16
        $this->assertNotNull($execution->entry_clarity);
        $this->assertNotNull($execution->entry_capture_id);
        $this->assertNotNull($execution->entry_stamped_at);
    }

    public function test_picks_the_nearest_capture_not_a_later_one(): void
    {
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));
        $nearest = $this->capture(CarbonImmutable::parse('2026-06-12 10:30:00', 'Asia/Kolkata'));
        $this->capture(CarbonImmutable::parse('2026-06-12 11:30:00', 'Asia/Kolkata')); // after entry — ignored

        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        app(StampEntryStructureAction::class)->execute($execution);

        $this->assertSame($nearest->id, $execution->fresh()->entry_capture_id);
    }

    public function test_no_capture_near_entry_leaves_columns_null_and_is_retryable(): void
    {
        // Only a capture AFTER entry exists — nothing at-or-before.
        $this->capture(CarbonImmutable::parse('2026-06-12 11:30:00', 'Asia/Kolkata'));
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        $this->assertNull(app(StampEntryStructureAction::class)->execute($execution));
        $execution->refresh();
        $this->assertNull($execution->entry_archetype);
        $this->assertNull($execution->entry_stamped_at); // unstamped → retryable
    }

    public function test_degraded_capture_is_not_stamped(): void
    {
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'), status: 'partial');
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        $this->assertNull(app(StampEntryStructureAction::class)->execute($execution));
        $this->assertNull($execution->fresh()->entry_stamped_at);
    }

    public function test_open_execution_is_eligible_planned_is_not(): void
    {
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));

        $open = $this->trade(ExecutionStatus::Open, '2026-06-12 11:00:00');
        $this->assertNotNull(app(StampEntryStructureAction::class)->execute($open));
        $this->assertNotNull($open->fresh()->entry_stamped_at);

        $planned = $this->trade(ExecutionStatus::Planned, '2026-06-12 11:00:00');
        $this->assertNull(app(StampEntryStructureAction::class)->execute($planned));
        $this->assertNull($planned->fresh()->entry_stamped_at);
    }

    private function capture(CarbonImmutable $at, string $status = 'ok'): OptionChainCapture
    {
        $cap = OptionChainCapture::create([
            'underlying' => 'NATURALGAS', 'exchange' => 'mcx_fo', 'expiry_date' => '2026-06-16',
            'captured_at' => $at, 'future_ref' => 250, 'future_oi' => 0, 'atm_strike' => 250,
            'leg_count' => 42, 'status' => $status, 'source' => 'kotak',
        ]);

        $strikes = [];
        for ($k = 200; $k <= 300; $k += 5) {
            $strikes[$k] = [200, 200]; // smeared background
        }
        $strikes[260] = [9000, 100];   // dominant call wall (resistance, above spot, in band)
        $strikes[255] = [3000, 100];   // adjacent twin → top-2 clarity
        $strikes[240] = [100, 9000];   // dominant put wall (support, below spot, in band)
        $strikes[245] = [100, 3000];

        foreach ($strikes as $strike => [$ce, $pe]) {
            OptionChainStrike::create([
                'capture_id' => $cap->id, 'strike' => (float) $strike,
                'ce_oi' => $ce, 'ce_ltp' => 0, 'ce_volume' => 0,
                'pe_oi' => $pe, 'pe_ltp' => 0, 'pe_volume' => 0,
            ]);
        }

        return $cap->load('strikes');
    }

    private function trade(ExecutionStatus $status, string $entryAt): StrategyExecution
    {
        $execution = StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => 'NATURALGAS',
            'market'                => Market::MCX,
            'direction'             => Direction::Long,
            'execution_environment' => ExecutionEnvironment::Live,
            'status'                => $status,
            'planned_quantity'      => '1',
            'planned_entry'         => '250',
            'planned_stop'          => '245',
            'planned_at'            => '2026-06-12 09:00:00',
            'opened_at'             => $status === ExecutionStatus::Planned ? null : $entryAt,
            'closed_at'             => $status === ExecutionStatus::Closed ? '2026-06-12 14:00:00' : null,
        ]);

        if ($status !== ExecutionStatus::Planned) {
            TradeLeg::create([
                'strategy_execution_id' => $execution->id, 'kind' => LegKind::Entry, 'side' => LegSide::Buy,
                'quantity' => '1', 'price' => '250', 'executed_at' => $entryAt,
            ]);
        }

        return $execution->fresh();
    }
}
