<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\RuleDraftList;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** Ideas and rule drafts as a list (mockup 123, owner 26 Dec 2026). */
class RuleDraftListTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-list-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function draft(string $name, bool $approve = false, array $ir = [], array $over = []): LabRuleDraft
    {
        $d = LabRuleDraft::create($over + ['file_hash' => hash('sha256', $name), 'status' => 'pending', 'errors' => [],
            'ir' => $ir + ['name' => $name] + RuleBlocksTest::londonPullback()]);
        if ($approve) {
            app(DecideRuleDraft::class)->approve($d, $this->owner);
        }

        return $d->fresh();
    }

    private function test(LabRuleDraft $d, ?array $result, string $kind = StrategyTestRun::OFFICIAL): StrategyTestRun
    {
        $run = StrategyTestRun::create(['strategy_version_id' => $d->strategy_version_id, 'market' => $d->ir['market'], 'period' => 'all', 'kind' => $kind, 'status' => 'queued']);
        if ($result !== null) {
            app(RecordTestRun::class)->finish($run, $result);
        }

        return $run;
    }

    private function row(LabRuleDraft $d): array
    {
        return app(RuleDraftList::class)->rows()->firstWhere('id', $d->id);
    }

    public function test_each_row_says_where_it_stands(): void
    {
        $pending = $this->draft('Pending rule');
        $broken = $this->draft('Broken rule', false, [], ['status' => 'needs_person', 'errors' => ['a', 'b']]);
        $no = $this->draft('Declined rule', false, [], ['status' => 'rejected']);
        $ready = $this->draft('Ready rule', true);
        $this->test($ready, ['trades' => 5, 'net_r' => 2.0], StrategyTestRun::EXPLORE);
        $busy = $this->draft('Busy rule', true);
        $this->test($busy, null);
        $done = $this->draft('Done rule', true);
        $this->test($done, ['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5]);
        $paper = $this->draft('Paper rule', true);
        $this->test($paper, ['trades' => 30, 'net_r' => 4.0, 'win_pct' => 50]);
        app(ChangeStrategyStage::class)($paper->version, 'xau', StrategyStage::Paper, $this->owner);

        $this->assertSame(['need', 'Waiting for your OK'], [$this->row($pending)['group'], $this->row($pending)['stage']]);
        $this->assertSame(['need', '2 things to fix'], [$this->row($broken)['group'], $this->row($broken)['stage']]);
        $this->assertSame('no', $this->row($no)['group']);
        $this->assertSame(['todo', true, null], [$this->row($ready)['group'], $this->row($ready)['can_test'], $this->row($ready)['result']], 'an explore run is not the backtest');
        $this->assertSame(['run', 'Backtest waiting'], [$this->row($busy)['group'], $this->row($busy)['stage']]);
        $this->assertSame(['done', -7.7, 'R', 24, 38], [$this->row($done)['group'], ...array_slice(array_values($this->row($done)['result']), 0, 4)]);
        $this->assertSame('On paper, 0 of 30 trades', $this->row($paper)['stage']);

        $this->actingAs($this->owner)->get('/admin/system/lab-requests')->assertOk()
            ->assertSeeInOrder(['Today', 'Paper rule', 'Done rule', 'Busy rule', 'Ready rule', 'Declined rule', '2 drafts need you', 'Broken rule', 'Pending rule'])
            ->assertSee('−7.7 R')->assertSee('24 trades')->assertSee('38% won')->assertSee('Showing 7 of 7');
    }

    public function test_a_result_shows_in_the_money_the_rule_risks_and_option_rules_in_rupees(): void
    {
        $money = \App\Domain\StrategyCompiler\Blocks\PerpRules::defaults();
        $trades = [['entry_ms' => 1770886800000, 'side' => 'long', 'entry' => 100, 'stop' => 99, 'exit' => 102, 'net_pts' => 1.9, 'r' => 1.9],
            ['entry_ms' => 1770996800000, 'side' => 'long', 'entry' => 100, 'stop' => 99, 'exit' => 99, 'net_pts' => -1.1, 'r' => -1.1]];
        $d = $this->draft('Sized rule', true, ['money' => $money]);
        $run = $this->test($d, ['trades' => 2, 'net_r' => 0.8, 'win_pct' => 50, 'trade_list' => $trades]);
        $want = \App\Domain\Strategy\Support\BacktestNumbers::of(\App\Domain\Strategy\Support\TestRunTrades::rows($run->fresh()), $run->fresh()->result, $money, 'xau', $d->ir['tz']);
        $got = $this->row($d)['result'];
        $this->assertEqualsWithDelta($want['net'], $got['net'], 0.001);
        $this->assertSame([$want['symbol'], 2, 50], [$got['unit'], $got['trades'], $got['won']]);

        $o = $this->draft('Option rule', true);
        $this->test($o, ['trades' => 57, 'net_r' => null, 'money' => ['trades' => 57, 'wins' => 31, 'net_inr' => -3453.0, 'charges_inr' => 2100.0]]);
        $this->assertSame(['net' => -3453.0, 'unit' => '₹', 'trades' => 57, 'won' => 54, 'costs' => 2100.0], $this->row($o)['result']);
        $this->assertSame('−₹3,453', RuleDraftList::money(-3453.0, '₹'));
    }

    public function test_every_draft_is_reachable_and_search_market_status_and_sort_work(): void
    {
        foreach (range(1, 38) as $i) {
            $this->draft('Rule '.$i, false, $i === 3 ? ['market' => 'btc'] : []);
        }
        $a = $this->draft('Alpha', true);
        $this->test($a, ['trades' => 20, 'net_r' => 9.0]);

        $c = Livewire::actingAs($this->owner)->test(LabRequests::class)->assertSee('Showing 39 of 39')->assertSee('38 drafts need you')->set('sort', 'need')->assertSee('Showing 15 of 39')->assertDontSee('>Rule 1<', false)
            ->call('more')->call('more')->assertSee('Showing 39 of 39')->assertSee('>Rule 1<', false)
            ->set('search', ' ALPHA gold')->assertSee('Showing 1 of 1')->assertSee('Alpha')
            ->set('search', '')->set('market', 'btc')->assertSee('Showing 1 of 1')->assertSee('Rule 3')
            ->set('search', 'zzz')->assertSee('Nothing matches.')->call('clearFilters')->assertSee('of 39')
            ->call('sortBy', 'best');
        $this->assertSame('Alpha', $c->viewData('rows')->first()['name']);
        $c->call('show', 'done')->assertSee('Showing 1 of 1');
        $c->call('show', 'no')->assertSee('Nothing matches.');
        $c->call('sortBy', 'drop table')->assertSet('sort', 'date');
    }

    public function test_run_backtest_on_a_row_queues_the_official_test_once(): void
    {
        $d = $this->draft('Ready rule', true);
        Livewire::actingAs($this->owner)->test(LabRequests::class)->assertSee('Run backtest')
            ->call('backtest', $d->id)->assertHasNoErrors()->assertSee('Backtest queued: Ready rule')->assertSee('Backtest waiting')->assertDontSee('Run backtest')
            ->call('backtest', $d->id)->assertHasNoErrors()->assertSee('Backtest queued: Ready rule');  // pressed twice
        $this->assertSame([1, StrategyTestRun::OFFICIAL], [StrategyTestRun::count(), StrategyTestRun::first()->kind]);
    }

    public function test_a_draft_opens_on_its_own_screen_and_goes_back_to_the_same_list(): void
    {
        $d = $this->draft('Done rule', true);
        $this->test($d, ['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5]);
        $this->draft('Other rule');
        $this->actingAs($this->owner)->get('/admin/system/lab-requests?draft='.$d->id.'&status=done&q=rule')->assertOk()
            ->assertSee('← Ideas and rule drafts')->assertSee('lab-requests?status=done&amp;q=rule', false)->assertSee('Backtest, after costs')->assertSee('Start paper')
            ->assertDontSee('Other rule');
        $this->get('/admin/system/lab-requests?draft=999')->assertOk()->assertSee('Other rule');
    }

    public function test_a_tested_row_draws_its_profit_line_from_its_trades(): void
    {
        $d = $this->draft('Done rule', true);
        $run = $this->test($d, ['trades' => 3, 'net_r' => 1.0, 'trade_list' => array_map(fn ($r, $i) => ['entry_ms' => 1770886800000 + $i * 86400000, 'r' => $r], [-1.0, 3.0, -1.0], [0, 1, 2])]);
        // running total 0, -1, 2, 1 in a box 28 (lowest) to 2 (highest)
        $this->assertSame(['path' => 'M0 19.3L24 28L48 2L72 10.7', 'zero' => 19.3], RuleDraftList::line($run->id));
        $one = $this->draft('One trade', true);
        $this->assertNull(RuleDraftList::line($this->test($one, ['trades' => 1, 'net_r' => 1.0, 'trade_list' => [['entry_ms' => 1770886800000, 'r' => 1.0]]])->id));
        Livewire::actingAs($this->owner)->test(LabRequests::class)->assertSee('M0 19.3L24 28', false);
    }

    public function test_several_drafts_are_archived_or_deleted_at_once_but_paper_and_real_trades_are_asked_alone(): void
    {
        [$a, $b, $c] = [$this->draft('Rule A'), $this->draft('Rule B', true), $this->draft('Paper rule', true)];
        $this->test($c, ['trades' => 30, 'net_r' => 4.0, 'win_pct' => 50]);
        app(ChangeStrategyStage::class)($c->version, 'xau', StrategyStage::Paper, $this->owner);
        $ids = [$a->id, $b->id, $c->id];
        Livewire::actingAs($this->owner)->test(LabRequests::class)
            ->call('archiveMany', $ids)->assertSee('Archived 2. 1 on paper left as it is: archive it one by one.')->assertDispatched('rows-retired')
            ->call('askDeleteMany', [$c->id])->assertSee('Nothing deleted')->assertSet('askingMany', null)
            ->call('askDeleteMany', $ids)->assertSee('Delete 2 strategies?')->assertSee('1 more on paper or with real trades')
            ->call('cancelAsk')->assertDontSee('Delete 2 strategies?')
            ->call('askDeleteMany', $ids)->call('deleteMany')->assertSee('Deleted 2.');
        $this->assertSame(['Paper rule'], LabRuleDraft::all()->pluck('ir.name')->all());
        $this->assertNull($c->fresh()->archived_at);
        Livewire::actingAs($this->owner)->test(LabRequests::class)->call('deleteMany')->assertOk();
        $this->assertSame(1, LabRuleDraft::count(), 'nothing goes without its question');
    }

    public function test_the_waiting_screen_shows_only_what_the_test_reported(): void
    {
        $d = $this->draft('Busy rule', true);
        $run = $this->test($d, null);
        $page = fn () => $this->actingAs($this->owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk();
        $page()->assertSee('Saved ✓ Waiting for the T40');
        $run->update(['status' => 'running']);
        $page()->assertSee('Reading')->assertSee('minute by minute');
        $file = \App\Domain\Strategy\Support\TestRunProgress::file($run->id);
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode(['phase' => 'trades', 'day_ms' => 1770973200000, 'share' => null, 'trades' => [[1770886800000, 812.5], [1770973200000, -300]]]));
        $page()->assertSee('Taking each trade by your rule')->assertDontSee('minute by minute');
        $p = \App\Domain\Strategy\Support\TestRunProgress::of($run->fresh());
        $this->assertSame(['phase' => 'trades', 'n' => 2, 'each' => 1, 'trades' => [['12 Feb 2026', 812.5], ['13 Feb 2026', -300.0]]], $p['draw']);
        File::put($file, json_encode(['phase' => 'checking', 'share' => 0.4, 'trades' => array_fill(0, 500, [1770886800000, 1])]));
        $page()->assertSee('Skill or luck?')->assertSee('40% done');
        $p = \App\Domain\Strategy\Support\TestRunProgress::of($run->fresh());
        $this->assertSame([500, 3, 167, 500.0], [$p['draw']['n'], $p['draw']['each'], count($p['draw']['trades']), array_sum(array_column($p['draw']['trades'], 1))]);
        File::put($file, 'half a fil');
        $page()->assertSee('minute by minute');
    }

    public function test_the_list_stays_light_as_drafts_grow(): void
    {
        $count = function () {
            DB::enableQueryLog();
            DB::flushQueryLog();
            app(RuleDraftList::class)->rows();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 3) as $i) {
            $this->test($this->draft('Tested '.$i, true), ['trades' => 1, 'net_r' => 1.0]);
        }
        $count();
        $few = $count();
        foreach (range(1, 9) as $i) {
            $this->draft('Ready '.$i, true);
        }
        $this->assertSame($few, $count());
    }

    public function test_the_public_server_shows_only_the_requests(): void
    {
        $this->draft('Private rule');
        config(['public_lab.site_only' => true]);
        $this->actingAs($this->owner)->get('/admin/system/lab-requests')->assertOk()->assertSee('Test requests')->assertDontSee('Private rule')->assertDontSee('New strategy');
    }
}
