<?php

namespace Tests\Feature\EndToEnd;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Livewire\Admin\StrategyBuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The owner's path through Step 5, as he clicks it (owner 21 Dec 2026: "These are the basic testing why not these things
 * are taken care"): build the NIFTY 09:20 straddle, press Save and backtest twice, see one draft and a visible testing
 * state, let the T40 runner take and finish the run through its own artisan command, then see the result and send it
 * to paper. The same path also runs in a real browser on MySQL (tests/e2e/save-and-backtest.mjs, START_HERE definition
 * of done): MySQL's JSON column reorders keys, which SQLite never does, and that is the bug this path missed.
 */
class SaveAndBacktestTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/tg-e2e-'.uniqid();
        File::ensureDirectoryExists($this->tmp.'/storage');
        $this->app->useStoragePath($this->tmp.'/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_save_and_backtest_twice_is_one_draft_then_testing_then_the_result_then_paper(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $page = fn () => Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('chooseTrade', 'options')->call('startBuilding')->call('useTemplate', 'short_straddle')
            ->call('toRule')->call('startKind', 'time')->call('toExits')->call('toReview')->set('ir.name', 'NIFTY 09:20 straddle');

        $b = $page()->assertSee('Every part is ready.')->assertSee('Save and backtest');
        $b->call('saveAndTest')->assertHasNoErrors()->assertSee('Saved ✓ Waiting for the T40')->assertSee('It starts within a minute or two.');
        $b->call('saveAndTest')->assertHasNoErrors()->assertSee('Saved ✓');  // a second press: nothing new
        $this->assertSame(1, LabRuleDraft::count());
        $this->assertSame(LabDraftStatus::Approved, LabRuleDraft::sole()->status);
        $run = StrategyTestRun::sole();

        $page()->assertSee('Saved ✓')->call('saveAndTest')->assertHasNoErrors();  // opened again later: no draft remembered
        $this->assertSame([1, 1], [LabRuleDraft::count(), StrategyTestRun::count()]);

        $this->artisan('strategy:test-runs', ['action' => 'due'])->assertSuccessful();
        $this->artisan('strategy:test-runs', ['action' => 'start', 'id' => $run->id])->assertSuccessful();
        $b->call('$refresh')->assertSee('Reading NIFTY 50 prices')->assertDontSee('Waiting for the T40');
        $file = $this->tmp.'/result.json';
        File::put($file, json_encode(['trades' => 2, 'net_r' => null, 'win_pct' => 50.0, 'verdict' => null, 'from_ms' => 1765770000000, 'to_ms' => 1765943000000,
            'money' => ['trades' => 2, 'wins' => 1, 'net_inr' => 720.5, 'charges_inr' => 236.0, 'worst_drawdown_inr' => -1120],
            'trade_list' => [['entry_ms' => 1765770000000, 'conf_ms' => 1765770000000, 'side' => 'long', 'status' => 'win', 'net_inr' => 1840.5, 'position_exit' => 'profit_inr'],
                ['entry_ms' => 1765856400000, 'conf_ms' => 1765856400000, 'side' => 'long', 'status' => 'loss', 'net_inr' => -2141, 'position_exit' => 'loss_inr', 'check_gap_min' => 5]]]));
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $run->id, 'arg' => $file])->assertSuccessful();

        $b->call('$refresh')->assertSee('After the backtest')->assertSee('+₹721')->assertSee('Your result is ready')->assertDontSee('You can leave this page')
            ->assertSee('Short straddle · Loss reached')->assertDontSee('Long ·')  // what was traded, not the chart's direction
            ->assertSee('(about every 5 min here)')->assertSee('Amounts are after charges.');
        $b->call('paperStage', true)->assertHasNoErrors()->assertSee('On paper');
    }
}
