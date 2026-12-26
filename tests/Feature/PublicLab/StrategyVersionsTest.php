<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\QueueChangeChecks;
use App\Domain\PublicLab\Actions\RetireRuleDraft;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\RuleDraftList;
use App\Domain\PublicLab\Support\StrategyFamily;
use App\Domain\PublicLab\Support\VersionScreen;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\TestRunProgress;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** One strategy, all its versions (mockup 128, owner 26 Dec 2026). */
class StrategyVersionsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-versions-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private static function straddle(?callable $change = null): array
    {
        $ir = ['name' => 'My straddle'] + json_decode(File::get(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $ir['setup'][0]['window'] = ['from' => '09:20', 'to' => '23:59'];

        return $change ? $change($ir) : $ir;
    }

    private function version(array $ir, ?LabRuleDraft $from = null): LabRuleDraft
    {
        $d = app(SaveBuiltRule::class)($ir, $from);
        app(DecideRuleDraft::class)->approve($d, $this->owner);

        return $d->fresh();
    }

    /** @param  list<?float>  $nets  one a day from 1 June, null = the day could not be priced */
    private function outcome(array $nets, array $kinds = [], int $first = 0): array
    {
        $at = fn (int $i) => CarbonImmutable::parse('2026-06-01 09:20', 'Asia/Kolkata')->addDays($first + $i)->getTimestampMs();
        $real = array_filter($nets, fn ($v) => $v !== null);

        return ['trades' => count($real), 'net_r' => null, 'from_ms' => $at(0) - 33_600_000, 'to_ms' => $at(count($nets)) - 33_600_000, 'engine' => RuleEngine::version(),
            'money' => ['trades' => count($real), 'wins' => count(array_filter($real, fn ($v) => $v > 0)), 'net_inr' => array_sum($real)],
            'trade_list' => array_map(fn ($v, $i) => ['entry_ms' => $at($i), 'side' => 'long', 'net_inr' => $v, 'position_exit' => $kinds[$i] ?? 'time'], $nets, array_keys($nets))];
    }

    private function finish(StrategyTestRun $run, array $result): StrategyTestRun
    {
        File::ensureDirectoryExists($this->dir.'/r');
        File::put($f = $this->dir.'/r/'.$run->id.'.json', json_encode($result));
        $this->assertSame(0, Artisan::call('strategy:test-runs', ['action' => 'finish', 'id' => $run->id, 'arg' => $f]), Artisan::output());

        return $run->fresh() ?? StrategyTestRun::withChanges()->find($run->id);
    }

    private function test(LabRuleDraft $d, ?array $result, array $over = []): StrategyTestRun
    {
        $run = StrategyTestRun::create($over + ['strategy_version_id' => $d->strategy_version_id, 'market' => $d->ir['market'], 'period' => 'all', 'kind' => StrategyTestRun::OFFICIAL, 'status' => 'queued']);

        return $result ? $this->finish($run, $result) : $run;
    }

    private static function exits(array $ir, float $profit, float $loss): array
    {
        $ir['position']['exits'] = [['kind' => 'profit_inr', 'value' => $profit], ['kind' => 'loss_inr', 'value' => $loss]];

        return $ir;
    }

    public function test_what_changed_is_named_setting_by_setting_and_each_change_is_a_rule_of_its_own(): void
    {
        $a = self::straddle(fn ($ir) => self::exits($ir, 3000, 2000));
        $a['position']['leg_stop'] = ['pct' => 50, 'others_to_cost' => true];
        $b = self::exits($a, 1500, 2000);
        $b['setup'][0]['window']['from'] = '10:00';
        unset($b['position']['leg_stop']);
        $rule = ['stop' => ['unit' => 'pct', 'value' => 50], 'then' => 'to_cost'];
        $b['position']['legs'][0]['exit'] = ['stop' => ['unit' => 'pct', 'value' => 34]] + $rule;
        $b['position']['legs'][1]['exit'] = $rule;
        $b['position']['exits'][] = ['kind' => 'lock_inr', 'value' => 1500, 'keep' => 500];

        $got = app(RuleChanges::class)->between($a, $b);
        $this->assertSame([['Start time', '09:20', '10:00'], ['Profit limit', '₹3,000', '₹1,500'], ['Profit lock', 'none', 'keeps ₹500 from ₹1,500'], ['Call stop', '50%', '34%']],
            array_map(fn ($c) => [$c['label'], $c['old'], $c['new']], $got), 'the older leg stop reads as the same rule on each leg');
        foreach ($got as $c) {
            $this->assertSame([], app(IrValidator::class)->validate($c['ir']), $c['label']);
        }
        $this->assertSame('10:00', $got[0]['ir']['setup'][0]['window']['from']);
        $this->assertSame([3000, 50], [(int) $got[0]['ir']['position']['exits'][0]['value'], $got[0]['ir']['position']['legs'][0]['exit']['stop']['value']], 'only the one change');
        $this->assertSame('09:20', $got[3]['ir']['setup'][0]['window']['from']);
        $this->assertSame([], app(RuleChanges::class)->between($a, ['name' => 'Another name'] + $a));
        $this->assertSame([['Stop on each leg', 'none', '50%'], ['When a leg stops, the others', 'stay open', 'move to cost']],
            array_map(fn ($c) => [$c['label'], $c['old'], $c['new']], app(RuleChanges::class)->between(self::straddle(), ['position' => ['leg_stop' => $a['position']['leg_stop']] + self::straddle()['position']] + self::straddle())));
    }

    public function test_every_setting_of_a_chart_rule_is_seen_too(): void
    {
        $a = RuleBlocksTest::londonPullback();
        $b = $a;
        $b['target']['params']['r'] = 3;
        $b['days'] = ['mon', 'tue'];
        $labels = array_column(app(RuleChanges::class)->between($a, $b), 'label');
        $this->assertSame(['Days', 'Target'], $labels);
        $c = $a;
        array_pop($c['setup']);
        $this->assertContains('How a trade starts', array_column(app(RuleChanges::class)->between($a, $c), 'label'));
        $c = ['odd_new_part' => ['x' => 1]] + $a;
        $this->assertSame([['label' => 'Other settings', 'old' => '', 'new' => 'changed', 'ir' => null]], app(RuleChanges::class)->between($a, $c), 'a setting without a name is still said');
    }

    public function test_a_changed_rule_is_the_next_version_even_with_a_new_name_and_a_copy_for_another_market_is_not(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(['name' => 'My straddle, tighter'] + self::straddle(fn ($ir) => self::exits($ir, 2000, 1000)), $one);
        $three = $this->version(self::straddle(fn ($ir) => self::exits($ir, 4000, 1000)), $one);
        $gold = $this->version(['name' => 'My straddle'] + RuleBlocksTest::londonPullback());

        $this->assertSame([$one->id, $one->version->strategy_id, 2], [$two->parent_id, $two->version->strategy_id, $two->version->version_number]);
        $family = StrategyFamily::of($three);
        $this->assertSame([$one->id, $two->id, $three->id], $family->pluck('id')->all());
        $this->assertSame($one->id, StrategyFamily::base($three, $family)->id, 'compared with the version it was opened from, not the one before it');
        $this->assertSame([$gold->id], StrategyFamily::of($gold)->pluck('id')->all());
        app(RetireRuleDraft::class)->archive($one);
        $this->assertSame([$two->id, $three->id], StrategyFamily::of($three)->pluck('id')->all());
        $this->assertSame($two->id, StrategyFamily::base($three, StrategyFamily::of($three))->id);
    }

    public function test_the_old_versions_get_the_one_before_them_as_their_parent(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 2000, 1000)));
        $other = $this->version(['name' => 'Alone'] + RuleBlocksTest::londonPullback());
        $m = require database_path('migrations/2026_12_26_200000_add_versions_to_rule_drafts.php');
        $m->down();
        $m->up();
        $this->assertSame([null, $one->id, null], [$one->fresh()->parent_id, $two->fresh()->parent_id, $other->fresh()->parent_id]);
    }

    public function test_versions_are_compared_only_on_the_days_all_of_them_were_tested(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 2000, 1000)), $one);
        $three = $this->version(self::straddle(fn ($ir) => self::exits($ir, 2500, 1500)), $two);
        $this->test($one, $this->outcome([-500, 100, -200, 300, 900], ['loss_inr']));
        $this->test($two, $this->outcome([-9000, 200, null, 100, 50], ['loss_inr', 'time', 'time', 'loss_inr']));   // 3 June could not be priced
        $this->test($three, $this->outcome([100, -300, 400], [], 1));                                               // starts a day later, ends on 4 June

        $c = app(VersionScreen::class)->of($three);
        // left: 2 and 4 June
        $this->assertSame(['₹', '2026-06-02', '2026-06-04', 2], [$c['compare']['unit'], $c['compare']['from'], $c['compare']['to'], $c['compare']['days']]);
        $this->assertSame([1 => 400.0, 2 => 300.0, 3 => 500.0], array_map(fn ($v) => $v['net'], $c['compare']['versions']));
        $this->assertSame('Version 3 makes the most, and version 2 makes least.', $c['verdict']);
        $this->assertSame(['first', '', 'makes most'], array_column($c['versions'], 'says'));
        $this->assertSame([2, 1], [$c['base'], $c['compare']['versions'][2]['limited']]);
        $this->assertNull($c['compare']['big_days'], 'the market’s moves are not known');
    }

    public function test_the_verdict_says_who_loses_least_and_near_ties_count_as_the_same(): void
    {
        $one = $this->version(self::straddle());
        $d = [$one];
        foreach ([[2000, 1000], [2500, 1000], [3500, 900]] as [$p, $l]) {
            $d[] = $this->version(self::straddle(fn ($ir) => self::exits($ir, $p, $l)), end($d));
        }
        foreach ([[-13264, 0], [-3451, 0], [-2874, 0], [-30504, 0]] as $i => $nets) {
            $this->test($d[$i], $this->outcome($nets) + ($i === 3 ? ['day_moves' => ['2026-06-01' => 10, '2026-06-02' => -300]] : []));
        }
        $c = app(VersionScreen::class)->of($d[3]);
        $this->assertSame('No version makes money yet. Versions 2 and 3 lose least, and version 4 loses most.', $c['verdict']);
        $this->assertSame(['first', 'loses least', 'loses least', 'newest'], array_column($c['versions'], 'says'));

        $list = app(RuleDraftList::class)->rows();
        $this->assertCount(1, $list, 'one row for the strategy');
        $r = $list->first();
        $this->assertSame([$d[3]->id, 4, 'done', '4 versions, newest tested today', -2874.0, 'version 3 loses least'],
            [$r['id'], $r['versions'], $r['group'], $r['stage'], $r['result']['net'], $r['result']['says']]);
        $this->assertCount(1, RuleDraftList::filter($list, '#'.$one->id, ''), 'an older version is still found');

        app(ChangeStrategyStage::class)($d[1]->version, 'nifty', StrategyStage::Paper, $this->owner);
        $this->assertSame(['paper', '4 versions, version 2 on paper, 0 of 30 trades'], array_values(array_intersect_key(app(RuleDraftList::class)->rows()->first(), ['group' => 1, 'stage' => 1])));

        Livewire::test(LabRequests::class)->assertSee('version 3 loses least')->assertSee('Showing 1 of 1')
            ->call('archiveMany', $r['ids'])->assertSee('Archived 3. 1 on paper left as it is')
            ->set('status', 'arch')->assertSee('Archived, version 4');
    }

    public function test_calm_and_big_move_days_split_a_result_by_the_markets_own_moves(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 2000, 1000)), $one);
        $this->test($one, $this->outcome([10, 20, 30, 40, 50, 60, 70, 80, -900]));
        $moves = [];
        foreach ([5, -6, 7, 200, -8, 9, 10, 150, -300] as $i => $v) {
            $moves[sprintf('2026-06-%02d', $i + 1)] = $v;
        }
        $this->test($two, $this->outcome([10, 20, 30, 40, 50, 60, 70, 80, -100]) + ['day_moves' => $moves]);
        $c = app(VersionScreen::class)->of($two)['compare'];
        $this->assertSame([3, 150.0, -780.0, 240.0], [$c['big_days'], (float) $c['big_from'], $c['versions'][1]['big'], $c['versions'][1]['calm']]);
    }

    public function test_each_change_is_measured_on_its_own_after_the_official_test_and_never_counts_as_a_result(): void
    {
        $one = $this->version(self::straddle(fn ($ir) => self::exits($ir, 3000, 2000)));
        $this->test($one, $this->outcome([100, 100, 100]));
        $two = $this->version(self::straddle(function ($ir) {
            $ir['setup'][0]['window']['from'] = '10:00';

            return self::exits($ir, 3000, 1000);
        }), $one);
        $this->test($two, $this->outcome([50, 50, -500]));

        $checks = StrategyTestRun::withChanges()->where('kind', StrategyTestRun::CHANGE)->orderBy('id')->get();
        $this->assertSame(['Start time', 'Loss limit'], $checks->pluck('change.label')->all());
        $this->assertSame(1, StrategyTestRun::where('strategy_version_id', $two->strategy_version_id)->count(), 'no query sees a check unless it asks');
        $this->assertSame('done', app(RuleDraftList::class)->rows()->first()['group'], 'the strategy does not look busy');
        $waiting = $this->test($this->version(['name' => 'Other'] + self::straddle()), null);
        Artisan::call('strategy:test-runs', ['action' => 'due']);
        $due = json_decode(Artisan::output(), true);
        $this->assertSame([$waiting->id, ...$checks->pluck('id')], array_column($due, 'id'), 'a test you asked for runs first');
        $this->assertSame(0, app(QueueChangeChecks::class)($two->version, 'nifty'), 'once');
        $ir = json_decode(File::get($due[1]['ir_file']), true);
        $this->assertTrue($ir['check']);
        $this->assertSame(['10:00', 2000], [$ir['ir']['setup'][0]['window']['from'], $ir['ir']['position']['exits'][1]['value']]);

        $e = app(VersionScreen::class)->of($two)['effects'];
        $this->assertSame([true, 0, 2, false], [$e['wait'], $e['done'], $e['all'], $e['ask']]);
        $first = $this->finish($checks[0], $this->outcome([0, 0, 0]));
        $this->finish($checks[1], $this->outcome([150, 100, 100]));
        $this->assertNull($first->result['verdict']);
        $this->assertFileDoesNotExist($due[1]['ir_file']);
        $e = app(VersionScreen::class)->of($two)['effects'];
        $this->assertSame([['label' => 'Start time 10:00', 'net' => -300.0], ['label' => 'Loss limit ₹1,000', 'net' => 50.0]], $e['rows']);
        Livewire::test(LabRequests::class, ['draftId' => $two->id])->assertSee('What each change did on its own')->assertSee('Start time 10:00')->assertDontSee('Measure each change');

        app(RetireRuleDraft::class)->delete($two, $this->owner);
        $this->assertSame(0, StrategyTestRun::withChanges()->where('strategy_version_id', $two->strategy_version_id)->count());
    }

    public function test_the_page_offers_to_measure_older_versions_and_a_failed_check_can_run_again(): void
    {
        $one = $this->version(self::straddle(fn ($ir) => self::exits($ir, 3000, 2000)));
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 1500, 1000)), $one);
        $this->test($two, $this->outcome([50, 50, -500]));   // the version before had no test yet: nothing to measure against
        $this->test($one, $this->outcome([100, 100, 100]));
        $this->assertSame(0, StrategyTestRun::withChanges()->where('kind', 'change')->count());

        $page = Livewire::test(LabRequests::class, ['draftId' => $two->id])
            ->assertSee('What you changed from version 1')->assertSee('Against version 1: worse by')->assertSee('Two changes at once.')
            ->assertSee('Send version 2 to paper')->assertSee('Change version 2')
            ->call('measure')->assertSee('0 of 2 done')->call('measure');
        $checks = StrategyTestRun::withChanges()->where('kind', 'change')->get();
        $this->assertCount(2, $checks, 'pressed twice');
        Artisan::call('strategy:test-runs', ['action' => 'fail', 'id' => $checks[0]->id, 'arg' => 'too much memory']);
        $page->call('$refresh')->assertSee('Measure each change')->call('measure')->assertSee('0 of 2 done');
        $this->assertCount(2, StrategyTestRun::withChanges()->where('kind', 'change')->get());
        $this->assertStringContainsString('few seconds', TestRunProgress::startsWhen($this->test($this->version(['name' => 'Other'] + self::straddle()), null)), 'a check is not ahead of a test you asked for');

        $page->call('version', $one->id)->assertSet('draftId', $one->id)->assertSee('What it does')->assertSee('Month by month')->assertSee('Version 1 in detail');
    }

    public function test_a_version_without_a_test_says_so_and_can_be_tested_here(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 1500, 1000)), $one);
        Livewire::test(LabRequests::class, ['draftId' => $two->id])->assertSee('No version has a finished backtest yet.')->assertSee('Backtest version 2')->assertSee('isn’t tested yet');
        $this->test($one, $this->outcome([100, 100, 100]));
        $run = $this->test($two, null);
        Livewire::test(LabRequests::class, ['draftId' => $two->id])->assertSee('Only version 1 has a finished backtest.')->assertSee('testing now');
        Artisan::call('strategy:test-runs', ['action' => 'fail', 'id' => $run->id, 'arg' => 'no data']);
        Livewire::test(LabRequests::class, ['draftId' => $two->id])->assertSee('The backtest of version 2 failed.');
        app(RetireRuleDraft::class)->archive($one);
        Livewire::test(LabRequests::class, ['draftId' => $two->id])->assertDontSee('All versions')->assertSee('Change in the builder');
    }

    public function test_deleting_all_versions_asks_once_and_names_them(): void
    {
        $one = $this->version(self::straddle());
        $two = $this->version(self::straddle(fn ($ir) => self::exits($ir, 1500, 1000)), $one);
        Livewire::test(LabRequests::class)->call('askDeleteMany', [$two->id, $one->id])->assertSee('Delete 2 versions of “My straddle”?')->assertSee('Version 1')
            ->call('deleteMany')->assertSee('Deleted 2.');
        $this->assertSame(0, LabRuleDraft::count());
    }
}
