<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Exceptions\ForwardTestTransitionException;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForwardTestLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function forwardTest(ForwardTestStatus $status = ForwardTestStatus::Active): ForwardTest
    {
        $strategy = StrategyDefinition::create([
            'name' => 'S', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 1]]]],
        ]);

        return ForwardTest::create([
            'user_id' => User::factory()->create()->id, 'strategy_definition_id' => $strategy->id,
            'instrument' => 'NIFTY', 'granularity' => 'm1', 'ruleset_snapshot' => $strategy->ruleset,
            'cost_model' => [], 'starting_capital' => 100000, 'baseline' => ['available' => false],
            'warmup_bars' => 0, 'status' => $status, 'deployed_at' => CarbonImmutable::parse('2026-05-14'),
        ]);
    }

    public function test_pause_resume_stop_happy_path(): void
    {
        $t = $this->forwardTest();

        $t->pause();
        $this->assertSame(ForwardTestStatus::Paused, $t->fresh()->status);

        $t->resume();
        $this->assertSame(ForwardTestStatus::Active, $t->fresh()->status);

        $t->stop();
        $this->assertSame(ForwardTestStatus::Stopped, $t->fresh()->status);
    }

    public function test_illegal_transitions_throw(): void
    {
        $stopped = $this->forwardTest(ForwardTestStatus::Stopped);
        $this->expectException(ForwardTestTransitionException::class);
        $stopped->pause(); // terminal — cannot leave Stopped
    }

    public function test_resuming_an_active_test_throws(): void
    {
        $active = $this->forwardTest();
        $this->expectException(ForwardTestTransitionException::class);
        $active->resume();
    }

    public function test_advance_all_skips_paused_tests(): void
    {
        $active = $this->forwardTest();
        $paused = $this->forwardTest(ForwardTestStatus::Paused);

        $this->artisan('forward:advance', ['--all' => true])->assertExitCode(0);

        $this->assertDatabaseHas('forward_test_snapshots', ['forward_test_id' => $active->id]);
        $this->assertDatabaseMissing('forward_test_snapshots', ['forward_test_id' => $paused->id]);
    }
}
