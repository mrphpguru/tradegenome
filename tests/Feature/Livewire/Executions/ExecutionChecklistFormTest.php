<?php

namespace Tests\Feature\Livewire\Executions;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\ExecutionChecklistForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExecutionChecklistFormTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $this->actingAs($this->user);
    }

    public function test_toggling_items_auto_saves_and_updates_readiness(): void
    {
        $exec = $this->execution();

        Livewire::test(ExecutionChecklistForm::class, ['executionId' => $exec->id])
            ->assertSet('authorized', true)
            ->set('bias_confirmed', true)
            ->assertSee('20% ready')
            ->set('risk_calculated', true)
            ->assertSee('40% ready');

        $this->assertDatabaseHas('execution_checklists', [
            'strategy_execution_id' => $exec->id,
            'user_id' => $this->user->id,
            'bias_confirmed' => true,
            'risk_calculated' => true,
            'trend_confirmed' => false,
        ]);
    }

    public function test_existing_checklist_is_rehydrated_on_mount(): void
    {
        $exec = $this->execution();
        \App\Domain\Preparation\Models\ExecutionChecklist::create([
            'strategy_execution_id' => $exec->id, 'user_id' => $this->user->id,
            'bias_confirmed' => true, 'trend_confirmed' => true, 'liquidity_identified' => true,
        ]);

        Livewire::test(ExecutionChecklistForm::class, ['executionId' => $exec->id])
            ->assertSet('bias_confirmed', true)
            ->assertSet('trend_confirmed', true)
            ->assertSet('liquidity_identified', true)
            ->assertSee('60% ready');
    }

    public function test_a_foreign_execution_is_not_authorized_and_never_persists(): void
    {
        $other = User::factory()->create();
        $otherStrategy = Strategy::create(['user_id' => $other->id, 'name' => 'O']);
        $otherVersion = StrategyVersion::create([
            'strategy_id' => $otherStrategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $foreign = $this->execution($other, $otherVersion);

        Livewire::test(ExecutionChecklistForm::class, ['executionId' => $foreign->id])
            ->assertSet('authorized', false)
            ->set('bias_confirmed', true);

        $this->assertDatabaseMissing('execution_checklists', ['strategy_execution_id' => $foreign->id]);
    }

    private function execution(?User $user = null, ?StrategyVersion $version = null): StrategyExecution
    {
        $user ??= $this->user;
        $version ??= $this->version;

        return StrategyExecution::create([
            'user_id' => $user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'BANKNIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Open->value,
            'planned_at' => now(),
            'opened_at' => now(),
        ]);
    }
}
