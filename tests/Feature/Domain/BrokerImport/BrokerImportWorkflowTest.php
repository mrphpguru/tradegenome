<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\BrokerImport\BrokerImportWorkflow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class BrokerImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_workflow_imports_real_positions_csv(): void
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Scalping EMA Mean Reverse',
        ]);
        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        $this->actingAs($user);

        $csv = file_get_contents(base_path('docs/Positions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('strategyVersionId', $version->id)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->assertSet('step', 'compose');

        $this->assertCount(8, $component->get('parsedRows'));

        // Auto-pair by strike should produce 4 trades (one per strike with CALL+PUT)
        $component->call('autoPairByStrike');
        $this->assertCount(4, $component->get('trades'));

        // Run the import
        $component->call('import')->assertSet('step', 'done');

        // DB assertions
        $this->assertSame(4, ExecutionGroup::where('user_id', $user->id)->count(), '4 ExecutionGroups (one per synthetic-strike trade)');
        $this->assertSame(8, StrategyExecution::where('user_id', $user->id)->count(), '8 StrategyExecutions (one per option position)');
        $this->assertSame(16, TradeLeg::query()->whereIn(
            'strategy_execution_id',
            StrategyExecution::where('user_id', $user->id)->pluck('id')
        )->count(), '16 TradeLegs (open+close per execution)');

        foreach (StrategyExecution::where('user_id', $user->id)->get() as $execution) {
            $this->assertSame(ExecutionStatus::Closed, $execution->status);
            $this->assertNotNull($execution->import_batch_id);
            $this->assertSame('kotak_neo_positions', $execution->imported_from);
            $this->assertSame($version->id, $execution->strategy_version_id);
            $this->assertNotNull($execution->execution_group_id);
        }

        // All groups should be under the chosen strategy version
        foreach (ExecutionGroup::where('user_id', $user->id)->get() as $group) {
            $this->assertSame($version->id, $group->strategy_version_id);
        }
    }

    public function test_rejects_non_kotak_csv_with_friendly_error(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $file = UploadedFile::fake()->createWithContent('bogus.csv', "header_a,header_b\n1,2\n");

        Livewire::test(BrokerImportWorkflow::class)
            ->set('strategyVersionId', $version->id)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->assertSet('step', 'upload')
            ->assertSet('parserError', fn ($v) => is_string($v) && str_contains($v, 'Kotak Neo Positions'));
    }

    public function test_creates_new_strategy_inline(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('newStrategyName', 'Iron Condor Daily')
            ->call('createStrategy');

        $strategy = Strategy::where('user_id', $user->id)->first();
        $this->assertNotNull($strategy);
        $this->assertSame('Iron Condor Daily', $strategy->name);

        $version = StrategyVersion::where('strategy_id', $strategy->id)->first();
        $this->assertNotNull($version);
        $this->assertSame(1, $version->version_number);
        $this->assertTrue((bool) $version->is_active);
        $this->assertSame($version->id, $component->get('strategyVersionId'));
    }

    public function test_new_trade_from_selected_creates_a_trade_with_long_legs(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $csv = file_get_contents(base_path('docs/Positions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('strategyVersionId', $version->id)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->set('selectedRowIndexes', [0, 4])
            ->call('newTradeFromSelected');

        $trades = $component->get('trades');
        $this->assertCount(1, $trades);
        $this->assertCount(2, $trades[0]['legs']);
        $this->assertSame('long', $trades[0]['legs'][0]['direction']);
        $this->assertSame('long', $trades[0]['legs'][1]['direction']);
        $this->assertSame([], $component->get('selectedRowIndexes'));
    }

    public function test_set_leg_direction_changes_direction(): void
    {
        $user = User::factory()->create();
        $version = $this->makeVersion($user);
        $this->actingAs($user);

        $csv = file_get_contents(base_path('docs/Positions.csv'));
        $file = UploadedFile::fake()->createWithContent('positions.csv', $csv);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('strategyVersionId', $version->id)
            ->set('tradingDate', '2026-05-20')
            ->set('csvFile', $file)
            ->call('parseAndContinue')
            ->call('autoPairByStrike')
            ->call('setLegDirection', 0, 0, 'short');

        $this->assertSame('short', $component->get('trades.0.legs.0.direction'));
    }

    private function makeVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);
        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
