<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Actions\StampEntryStructureAction;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Jobs\StampEntryStructureJob;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The automatic Execution Stamping trigger (MSC Phase 1 §1): observer → queued,
 * after-commit job. Trigger wiring is asserted with Bus::fake (dispatch intent);
 * job behaviour is asserted by invoking handle() directly. The action's own
 * stamping correctness is covered separately by StampEntryStructureActionTest.
 */
class AutoStampEntryStructureTest extends TestCase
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

        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'MCX', 'instrument_token' => '111',
            'symbol' => 'NATURALGAS25JUN26FUT', 'name' => 'NATURALGAS', 'instrument_type' => 'FUTCOM',
            'expiry_date' => '2026-06-25', 'is_active' => true,
        ]);
    }

    // ---- Trigger wiring ----------------------------------------------------

    public function test_open_transition_dispatches_the_stamp_job(): void
    {
        Bus::fake();

        $execution = $this->trade(ExecutionStatus::Planned, '2026-06-12 11:00:00');
        Bus::assertNotDispatched(StampEntryStructureJob::class); // planning is not an entry

        app(StrategyExecutionRepository::class)->update($execution, [
            'status' => ExecutionStatus::Open->value, 'opened_at' => '2026-06-12 11:00:00',
        ]);

        Bus::assertDispatched(StampEntryStructureJob::class, fn ($job) => $job->executionId === $execution->id);
    }

    public function test_import_create_of_a_closed_execution_dispatches_the_stamp_job(): void
    {
        Bus::fake();

        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        Bus::assertDispatched(StampEntryStructureJob::class, fn ($job) => $job->executionId === $execution->id);
    }

    public function test_planned_create_does_not_dispatch(): void
    {
        Bus::fake();

        $this->trade(ExecutionStatus::Planned, '2026-06-12 11:00:00');

        Bus::assertNotDispatched(StampEntryStructureJob::class);
    }

    public function test_replay_pnl_mutation_does_not_dispatch(): void
    {
        Bus::fake();

        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');
        Bus::assertDispatchedTimes(StampEntryStructureJob::class, 1); // from the create

        // Mirrors the orchestrator replay: realized_pnl changes, status does not.
        app(StrategyExecutionRepository::class)->update($execution, ['realized_pnl' => '1234.5600']);

        Bus::assertDispatchedTimes(StampEntryStructureJob::class, 1); // no second dispatch
    }

    public function test_once_stamped_a_later_transition_does_not_redispatch(): void
    {
        Bus::fake();

        $execution = $this->trade(ExecutionStatus::Open, '2026-06-12 11:00:00'); // create open → 1
        $execution->forceFill(['entry_stamped_at' => now(), 'entry_archetype' => 'diffuse'])->save();

        app(StrategyExecutionRepository::class)->update($execution, [
            'status' => ExecutionStatus::Closed->value, 'closed_at' => '2026-06-12 14:00:00',
        ]);

        Bus::assertDispatchedTimes(StampEntryStructureJob::class, 1); // set-once held
    }

    // ---- Job behaviour -----------------------------------------------------

    public function test_job_stamps_execution_when_capture_present(): void
    {
        Bus::fake(); // isolate: suppress the observer's auto-dispatch
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');
        $this->assertNull($execution->entry_stamped_at);

        (new StampEntryStructureJob($execution->id))->handle(app(StampEntryStructureAction::class));

        $execution->refresh();
        $this->assertNotNull($execution->entry_archetype);
        $this->assertNotNull($execution->entry_stamped_at);
    }

    public function test_job_leaves_null_then_command_retries_when_capture_arrives(): void
    {
        Bus::fake();
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        (new StampEntryStructureJob($execution->id))->handle(app(StampEntryStructureAction::class));
        $this->assertNull($execution->fresh()->entry_stamped_at); // no capture → retryable

        // Capture arrives; the backfill command retries the null row.
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));
        $this->artisan('structure:stamp-executions')->assertSuccessful();

        $this->assertNotNull($execution->fresh()->entry_stamped_at);
    }

    public function test_job_skips_a_degraded_capture(): void
    {
        Bus::fake();
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'), status: 'partial');
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        (new StampEntryStructureJob($execution->id))->handle(app(StampEntryStructureAction::class));

        $this->assertNull($execution->fresh()->entry_stamped_at);
    }

    public function test_job_swallows_action_failure_and_leaves_row_retryable(): void
    {
        Bus::fake();
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');

        $throwing = new class extends StampEntryStructureAction
        {
            public function __construct()
            {
            }

            public function execute(StrategyExecution $execution): ?\App\Domain\Execution\DTOs\EntryStructureStamp
            {
                throw new RuntimeException('boom');
            }
        };

        // Must not throw — a stamping miss can never fail the trade.
        (new StampEntryStructureJob($execution->id))->handle($throwing);

        $this->assertNull($execution->fresh()->entry_stamped_at);
    }

    public function test_job_is_idempotent_on_repeat(): void
    {
        Bus::fake();
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));
        $execution = $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');
        $action = app(StampEntryStructureAction::class);

        (new StampEntryStructureJob($execution->id))->handle($action);
        $first = $execution->fresh()->entry_archetype;

        (new StampEntryStructureJob($execution->id))->handle($action);
        $second = $execution->fresh()->entry_archetype;

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
    }

    // ---- After-commit semantics -------------------------------------------

    public function test_rolled_back_transaction_leaves_nothing_stamped(): void
    {
        $this->capture(CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata'));

        try {
            DB::transaction(function () {
                $this->trade(ExecutionStatus::Closed, '2026-06-12 11:00:00');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, StrategyExecution::query()->count());
    }

    // ---- Helpers -----------------------------------------------------------

    private function capture(CarbonImmutable $at, string $status = 'ok'): OptionChainCapture
    {
        $cap = OptionChainCapture::create([
            'underlying' => 'NATURALGAS', 'exchange' => 'mcx_fo', 'expiry_date' => '2026-06-16',
            'captured_at' => $at, 'future_ref' => 250, 'future_oi' => 0, 'atm_strike' => 250,
            'leg_count' => 42, 'status' => $status, 'source' => 'kotak',
        ]);

        $strikes = [];
        for ($k = 200; $k <= 300; $k += 5) {
            $strikes[$k] = [200, 200];
        }
        $strikes[260] = [9000, 100];
        $strikes[255] = [3000, 100];
        $strikes[240] = [100, 9000];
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
