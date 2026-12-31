<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\Strategy\Support\TestRunProgress;
use App\Domain\Strategy\Support\TestRunWake;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redis;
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
            ->assertSee('Test now')->assertSee('None yet.')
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
            'trade_list' => [['entry_ms' => 1770886800000, 'conf_ms' => 1770885000000, 'side' => 'sell', 'entry' => '2950.1', 'stop' => '2960.0',
                'exit' => '2940.2', 'exit_kind' => 'target', 'r' => 0.97]],
            'sealed' => ['trades' => 4, 'net_r' => -4.0], 'second_market' => ['market' => 'xag', 'trades' => 20, 'net_r' => -0.5],
            'verdict' => 'did_not_hold_up', 'verdict_basis' => 'net after fees -7.7R']));
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $official->id, 'arg' => $file])->assertSuccessful();
        File::put($this->dir.'/ex.json', json_encode(['trades' => 20, 'net_r' => -3.7, 'from_ms' => 1767205800000, 'to_ms' => 1760380200000]));
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $explore->id, 'arg' => $this->dir.'/ex.json'])->assertSuccessful();
        $this->artisan('strategy:test-runs', ['action' => 'fail', 'id' => $explore->id, 'arg' => 'x'])->assertFailed();

        $this->assertSame(TestRunStatus::Done, $official->fresh()->status);
        $this->assertNull($explore->fresh()->result['verdict'], 'an explore run never carries a verdict');

        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('❌ Did not hold up')->assertSee('net after fees -7.7R')
            ->assertSee('Last 2 months, kept unseen: 4 trades, −4.0 R.', false)->assertSee('Same rule on Silver: −0.5 R.', false)
            // an imported gold rule carries a trade size since the crypto money step, so its result is the one listed trade in rupees
            ->assertSee('Backtest, Gold, all our data → +₹485 on 1 trades')->assertSee('1 Jan–13 Oct')->assertSee('See all 1 trades')->assertSee('Target')
            ->assertSee('/system/strategy-builder/story/'.$d->version->id.'/1770885000000?market=', false)->assertSee('Approved version');
    }

    public function test_a_run_left_running_with_no_process_is_failed_and_never_run_again(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = $this->approved($owner);
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->call('testNow');
        $run = StrategyTestRun::first();
        $this->artisan('strategy:test-runs', ['action' => 'start', 'id' => $run->id])->assertSuccessful();
        $this->artisan('strategy:test-runs', ['action' => 'stale', 'id' => 45])->assertSuccessful()->expectsOutput('{"failed":[]}');
        $run->update(['started_at' => now()->subMinutes(50)]);  // 22 Dec: run 15 killed for memory, still 'running'
        $this->artisan('strategy:test-runs', ['action' => 'stale', 'id' => 45])->assertSuccessful()->expectsOutput('{"failed":['.$run->id.']}');
        $run->refresh();
        $this->assertSame(TestRunStatus::Failed, $run->status);
        $this->assertStringContainsString('Stopped: no result after 45 minutes', $run->error);
        $this->artisan('strategy:test-runs', ['action' => 'due'])->assertSuccessful()->expectsOutput('[]');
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

    public function test_paper_opens_after_the_official_test_and_sentinel_reads_the_stage(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = $this->approved($owner);
        $c = Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->assertSee('Opens after the backtest on all our data.')
            ->call('paper', 'xau', true)->assertSee('Run the official test (All our data) on this market first.');

        $c->call('testNow');
        $run = StrategyTestRun::first();
        $file = $this->dir.'/res.json';
        File::put($file, json_encode(['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5, 'verdict' => 'did_not_hold_up']));
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => $run->id, 'arg' => $file])->assertSuccessful();

        $c->call('paper', 'xau', true)->assertHasNoErrors()->assertSee('Paper trading started on Gold.')
            ->assertSee('Pause')->assertSee('0 of 30 trades');
        $v = $d->version;
        Artisan::call('strategy:stages');
        $stages = json_decode(Artisan::output(), true);
        $this->assertSame([$v->id, $v->ir['key'], 'xau', 'paper'], [$stages[0]['version_id'], $stages[0]['ir_key'], $stages[0]['market'], $stages[0]['stage']]);
        $this->assertSame([1, $run->id], [$stages[0]['version_number'], $stages[0]['run_id']]);
        $this->assertSame(app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class)->startWords($v->ir), $stages[0]['words']);

        File::ensureDirectoryExists(PaperRecord::dir());
        File::put(PaperRecord::dir().'/v'.$v->id.'__xau.json', json_encode(['since' => '2026-12-14T08:00:00Z',
            'summary' => ['trades' => 3, 'win_pct' => 66.7, 'net_r' => 1.5, 'avg_r' => 0.5]]));
        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('3 of 30 trades')->assertSee('67% won')->assertSee('+1.5 R')->assertSee('Start paper trading, Gold')->assertDontSee('Every second');

        // the every-second check beside it (alerts/legwatch.py, owner 27 Dec 2026)
        $at = now()->subDay();
        $trade = fn (string $state, ?float $net, string $minute, float $was, int $i) => ['at_ms' => $at->copy()->addMinutes($i)->getTimestampMs(), 'state' => $state, 'net_inr' => $net, 'seconds' => 900, 'checked_ms' => now()->getTimestampMs(),
            'minute' => ['status' => $minute, 'net_inr' => $was]];
        File::ensureDirectoryExists(PaperRecord::secondsDir());
        File::put(PaperRecord::secondsDir().'/v'.$v->id.'__xau.json', json_encode(['trades' => ['a' => $trade('final', -2050, 'loss', -2310, 0), 'b' => $trade('final', 900, 'win', 1200, 1),
            'c' => $trade('open', 450, 'open', 400, 2), 'd' => ['seconds' => 0] + $trade('final', 10, 'win', 10, 3)]]));
        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertSee('The same 2 trades, checked two ways')->assertSee('−₹1,110')->assertSee('−₹1,150')
            ->assertSee('A trade is open and checked every second')->assertSee('+₹450');

        $c->call('paper', 'xau', false)->assertSee('Paper trading paused on Gold.')->assertSee('Start again');
        $this->artisan('strategy:stages')->assertSuccessful()->expectsOutput('[]');

        // the Strategies page of a market (mockup 136): the finished test of every version not archived, ₹ for option legs
        $tested = function () {
            Artisan::call('strategy:stages', ['--tested' => true]);

            return json_decode(Artisan::output(), true);
        };
        $this->assertSame([[$v->id, 'xau', 'r', 24, -7.7, null]], array_map(fn ($t) => [$t['version_id'], $t['market'], $t['unit'], $t['trades'], $t['net'], $t['fall']], $tested()));
        $run->refresh()->forceFill(['result' => ['money' => ['trades' => 5, 'net_inr' => 120.5, 'worst_drawdown_inr' => -80.0]] + $run->result])->save();
        $this->assertSame(['inr', 5, 120.5, 80.0], [$tested()[0]['unit'], $tested()[0]['trades'], $tested()[0]['net'], (float) $tested()[0]['fall']]);
        $d->forceFill(['archived_at' => now()])->save();
        $this->assertSame([], $tested());
    }

    public function test_a_queued_test_wakes_sentinel_and_the_waiting_words_stay_true(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $v = $this->approved($owner)->version;
        Redis::shouldReceive('rpush')->twice()->with(TestRunWake::NOTES, '1');
        Redis::shouldReceive('ltrim')->twice()->with(TestRunWake::NOTES, -1, -1);
        $queue = app(QueueTestRun::class);
        $first = $queue($v, 'xau', '3m', $owner);
        $second = $queue($v, 'xau', '6m', $owner);

        $this->assertSame('It starts in a few seconds.', TestRunProgress::startsWhen($first));
        $this->assertStringStartsWith('One test is ahead of it.', TestRunProgress::startsWhen($second));
        $this->travel(30)->seconds();
        $this->assertSame('It starts within a minute or two.', TestRunProgress::startsWhen($first));  // no wake-up came
    }

    public function test_a_test_is_queued_without_redis_too(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $v = $this->approved($owner)->version;
        Redis::shouldReceive('rpush')->once()->andThrow(new \RuntimeException('redis down'));

        $this->assertSame('queued', app(QueueTestRun::class)($v, 'xau', '3m', $owner)->status->value);
    }
}
