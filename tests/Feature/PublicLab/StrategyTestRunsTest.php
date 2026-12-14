<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** Strategy control panel phase 1 (mockup 115): the owner's Test now, Sentinel's write-back, the panel and history. */
class StrategyTestRunsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-runs-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir.'/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function approved(User $owner): LabRuleDraft
    {
        $path = $this->dir.'/d.json';
        File::put($path, json_encode(['draft_version' => 1, 'request_id' => 12, 'url' => 'https://youtu.be/ci24AdpcRaA',
            'model' => 'gemini', 'summary' => 'London pullback.', 'ir' => RuleBlocksTest::londonPullback(), 'choices' => [], 'marks' => [], 'not_fitting' => []]));
        $this->artisan('lab:draft-import', ['files' => [$path]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertSuccessful();

        return $d->fresh();
    }

    public function test_the_owner_queues_an_official_test_once_and_explore_runs_freely(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = $this->approved($owner);

        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])
            ->assertSee('Test now')->assertSee('No official test yet')
            ->call('testNow')->assertHasNoErrors()->assertSee('Test queued: Gold')
            ->call('testNow')->assertSee('has already run')
            ->set('testPeriod', '3m')->call('testNow')->assertSee('Test queued: Gold')
            ->set('testPeriod', 'custom')->set('testFrom', '2026-03-01')->set('testTo', '2026-02-01')->call('testNow')
            ->assertSee('The start date must be before the end date.');

        $runs = StrategyTestRun::orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertSame([StrategyTestRun::OFFICIAL, 'xag'], [$runs[0]->kind, $runs[0]->second_market]);
        $this->assertSame([StrategyTestRun::EXPLORE, null], [$runs[1]->kind, $runs[1]->second_market]);
        $this->assertSame($owner->id, $runs[0]->requested_by);
    }

    public function test_sentinel_reads_due_runs_and_writes_results_back_through_the_command(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = $this->approved($owner);
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->call('testNow')
            ->set('testPeriod', '6m')->call('testNow');
        [$official, $explore] = StrategyTestRun::orderBy('id')->get()->all();

        $this->artisan('strategy:test-runs', ['action' => 'due'])->assertSuccessful()
            ->expectsOutputToContain('"ir_file":"'.$this->dir.'/storage/bot-sentinel/strategy-ir/'.$d->version->ir['key'].'.v'.$d->version->id.'.json"');
        $this->artisan('strategy:test-runs', ['action' => 'start', 'id' => $official->id])->assertSuccessful();
        $this->assertSame(TestRunStatus::Running, $official->fresh()->status);

        $file = $this->dir.'/res.json';
        File::put($file, json_encode(['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5, 'random_beaten_pct' => 9.0,
            'sealed' => ['trades' => 4, 'net_r' => -4.0], 'second_market' => ['market' => 'xag', 'trades' => 20, 'net_r' => -0.5],
            'verdict' => 'did_not_hold_up', 'verdict_basis' => 'net after fees -7.7R']));
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $official->id, 'arg' => $file])->assertSuccessful();
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $explore->id, 'arg' => $file])->assertSuccessful();
        $this->artisan('strategy:test-runs', ['action' => 'fail', 'id' => $explore->id, 'arg' => 'x'])->assertFailed();

        $this->assertSame(TestRunStatus::Done, $official->fresh()->status);
        $this->assertNull($explore->fresh()->result['verdict'], 'an explore run never carries a verdict');

        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('❌ Did not hold up')->assertSee('on 24 trades, −7.7 R after costs.', false)
            ->assertSee('Sealed months: 4 trades, −4.0 R.', false)->assertSee('Silver: −0.5 R.', false)
            ->assertSee('Test now, Gold, all data → −7.7 R on 24 trades')->assertSee('Approved version');
    }

    public function test_a_failed_official_run_can_be_queued_again(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = $this->approved($owner);
        $c = Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->call('testNow');
        $this->artisan('strategy:test-runs', ['action' => 'fail', 'id' => StrategyTestRun::first()->id, 'arg' => 'no candles'])->assertSuccessful();
        $c->call('testNow')->assertHasNoErrors();
        $this->assertSame(2, StrategyTestRun::count());
    }
}
