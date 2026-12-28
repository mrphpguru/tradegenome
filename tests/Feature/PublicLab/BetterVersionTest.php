<?php

namespace Tests\Feature\PublicLab;

use App\Domain\StrategyCompiler\Blocks\OpenFor;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\AutoTrade\Support\BuilderRuleCatalog;
use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\RetireRuleDraft;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Actions\StartSearch;
use App\Domain\PublicLab\Support\SearchDesk;
use App\Domain\PublicLab\Support\StrategyFamily;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use App\Livewire\Admin\BetterVersion;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** "Find a better version" (mockup 129, owner 26 Dec 2026): choose, start, watch, read, save, search further; the tested dates on every screen. */
class BetterVersionTest extends TestCase
{
    use RefreshDatabase;

    private const LEARN = '17 Jun to 23 Oct 2026';

    private const EXAM = '26 Oct to 24 Dec 2026';

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-search-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($this->owner);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-26 22:30', 'Asia/Kolkata'));
        $this->travelTo(CarbonImmutable::parse('2026-12-26 22:30', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_php_and_python_make_the_same_rule_from_the_same_edits(): void
    {
        $sample = json_decode(File::get(base_path('contracts/samples/strategy_search_ops.json')), true);
        $space = app(SearchSpace::class)->of($sample['ir']);
        foreach ($sample['cases'] as $c) {
            $this->assertEquals($c['rule'], SearchSpace::apply($sample['ir'], $c['ops']), json_encode($c['choice']));
        }
        foreach ($space as $s) {
            foreach ($s['values'] as $i => $v) {
                $rule = SearchSpace::rule($sample['ir'], $space, [$s['id'] => $i]);
                $this->assertSame([], app(IrValidator::class)->validate($rule), "{$s['id']} {$v['label']}");
                if ($i === $s['at']) {
                    $this->assertSame([], app(RuleChanges::class)->between($sample['ir'], $rule), "{$s['id']}: its own value changes nothing");
                }
            }
        }
        $bench = File::get(base_path('bots/tradegenome_sentinel/strategies/bench.py'));
        $this->assertMatchesRegularExpression('/^SEALED_DAYS = '.SearchSpace::config()['sealed_days'].'\b/m', $bench, 'the hidden days are the bench’s sealed days');
    }

    public function test_the_first_screen_shows_the_dates_the_combinations_and_starts_one_search(): void
    {
        $d = $this->tested($this->version());
        Livewire::test(LabRequests::class, ['draftId' => $d->id])->assertSee('Find a better version');
        $page = $this->page($d)->assertSee('Let me find a better version')->assertSee(self::LEARN)->assertSee(self::EXAM)
            ->assertSee('90 trading days with option prices, 3 more left out')->assertSee('hidden until the end');
        $desk = app(SearchDesk::class)->of($d);
        [$one, $mix, $near] = SearchDesk::count($desk['space'], $desk['on']);
        $page->assertSee('Start up to '.($one + $mix + $near).' tests');
        $first = $desk['space'][0];
        $page->call('tile', $first['id'])->assertSee($first['long'])->call('value', $first['id'], 0)->assertSet('on.'.$first['id'], range(1, count($first['values']) - 1))
            ->call('value', $first['id'], 99)->call('whole', $first['id'])->assertSet('on.'.$first['id'], [])->assertSee('Try all of them');
        $this->assertSame(0, Artisan::call('strategy:searches', ['action' => 'plan', 'id' => $d->id, 'arg' => $trial = $this->dir.'/trial.json']));
        $this->assertSame([null, 0], [json_decode(File::get($trial), true)['exam'], StrategySearch::count()], 'a trial run records nothing and never sees the hidden days');
        $page->call('start')->call('start')->assertHasNoErrors()->assertSee('Starting the search')->assertSee(self::LEARN)->assertSee(self::EXAM);
        $s = StrategySearch::sole();
        $this->assertSame([], $s->plan['settings'][0]['chosen']);
        $this->assertSame(['from' => '2026-06-17', 'to' => '2026-10-23'], $s->plan['learn']);
        $this->assertEquals($s->plan, json_decode(File::get($s->planFile()), true));
        Artisan::call('strategy:searches', ['action' => 'due']);
        $this->assertSame([['id' => $s->id, 'plan_file' => $s->planFile()]], json_decode(Artisan::output(), true));

        $this->sentinel('start', $s);
        // owner 27 Dec 2026: "I pressed the button but nothing is happening": the first step shows what it does, day by day
        $page->call('$refresh')->assertSee('Running version 1 again first')->assertSee('tg-wait-bar', false);
        File::put(StrategySearch::folder()."/progress-{$s->id}.json", json_encode(['phase' => 'base', 'share' => 0.42, 'day' => '2026-08-12', 'trades' => [['2026-08-11', 300], ['2026-08-12', -120]]]));
        $page->call('$refresh')->assertSee('Now at 12 Aug 2026')->assertSee('aria-valuenow="42"', false)->assertSee('12 Aug 2026&quot;,-120', false);
        File::put(StrategySearch::folder()."/progress-{$s->id}.json", json_encode(['phase' => 'learn', 'round' => 2, 'plan' => [54, 200, 60], 'now' => [['start' => '09:40', 'loss' => '₹1,500'], ['start' => '09:50']],
            'share' => 0.5, 'day' => '2026-08-12', 'done' => 60, 'dots' => [[9000, -2000], [8000, 500]]]));
        $page->call('$refresh')->assertSee('61 of 314 tests done')->assertSee('12 Aug 2026')->assertSee('Start 09:40')->assertSee(self::LEARN);
        Livewire::test(LabRequests::class, ['draftId' => $d->id])->assertSee('Search running');
        $page->call('stop')->assertSee('Let me find a better version');
        $this->assertSame(SearchStatus::Stopped, $s->fresh()->status);
        $this->assertFileExists(StrategySearch::folder().'/stop-'.$s->id);
        $this->assertSame(1, Artisan::call('strategy:searches', ['action' => 'finish', 'id' => $s->id, 'arg' => 'x']), 'a stopped search takes no result');
    }

    public function test_a_winner_becomes_the_next_version_once_and_the_next_search_has_no_exam_left(): void
    {
        $d = $this->tested($this->version());
        $this->page($d)->call('start');
        $this->finish($s = StrategySearch::sole(), true);
        $page = $this->page($d)->assertSee('1 of 3 survived')->assertSee(self::LEARN)->assertSee(self::EXAM)->assertSee('42 days, used once')->assertSee('Save as version 2')->assertSee('92 trading days that every test has prices for')->assertSee('On all its 94 days version 1 made')
            ->assertSee('Sit in a safe zone')->assertSee('It also earned on days it had never seen');
        $page->call('save')->call('save')->assertHasNoErrors();
        $new = LabRuleDraft::latest('id')->first();
        $page->assertRedirect(route('system.lab-requests', ['draft' => $new->id]));
        $this->assertSame([2, 2], [$new->version->version_number, LabRuleDraft::count()]);
        $this->assertSame([], app(RuleChanges::class)->between(SearchSpace::rule($d->ir, $s->fresh()->plan['settings'], $s->fresh()->winner()), $new->ir));
        $this->assertCount(1, app(RuleChanges::class)->between($d->ir, $new->ir), 'one setting changed');
        $this->assertSame(1, StrategyTestRun::where('strategy_version_id', $new->strategy_version_id)->where('kind', 'official')->count(), 'its own backtest is queued');
        $this->page($d)->assertSee('Open version 2');

        $this->page($new)->assertSee('Run the backtest of version 2 first');
        $run = StrategyTestRun::where('strategy_version_id', $new->strategy_version_id)->sole();
        $this->backtest($run, $new);
        $again = $this->page($new->fresh())->assertSee('Is there more in version 2?')->assertSee('search 1, 3 tests')->assertSee('20 new trading days')->assertSee('already used once')->assertSee(self::LEARN)
            ->assertSee('tests will have used the same days');
        $on = $again->get('on');
        $groups = array_column(app(SearchDesk::class)->of($new)['space'], 'group', 'id');
        foreach ($on as $k => $v) {
            $this->assertSame($groups[$k] === 'trade', $v !== [], "{$k}: a second search opens the trade itself");
        }
        $again->call('start');
        $second = StrategySearch::latest('id')->first();
        $this->assertNull($second->plan['exam']);
        $this->assertTrue($second->plan['further']);

        app(RetireRuleDraft::class)->delete($d, $this->owner);
        $this->assertSame([$second->id], StrategySearch::pluck('id')->all(), 'deleting a version takes its search along');
    }

    public function test_settings_that_failed_the_exam_are_not_offered_again(): void
    {
        $d = $this->tested($this->version());
        $this->page($d)->call('start');
        $this->finish($first = StrategySearch::sole(), true, passed: false);
        $this->page($d)->assertSee('No better version found')->set('again', true)->call('start');
        $second = StrategySearch::latest('id')->first();
        $k = $first->plan['settings'][0]['id'];
        $this->assertSame([], app(RuleChanges::class)->between(SearchSpace::rule($d->ir, $first->plan['settings'], [$k => $first->plan['settings'][0]['at'] === 2 ? 3 : 2]), $second->plan['failed'][0]));
        $this->finish($second, true, exam: false);  // a search made before this rule existed
        $page = $this->page($d)->assertSee('already sat the final exam and did not pass')->assertSee('version 1 made −₹900');
        $page->call('save');
        Livewire::test(LabRequests::class, ['draftId' => LabRuleDraft::latest('id')->value('id')])->assertSee('Exam days')->assertSee('+₹400')->assertSee('Pricing each exam trade');
        $this->assertSame(2, StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->count(), 'saving a rule that sat the exam prices its exam days, and its rival’s');
    }

    public function test_the_exam_days_are_shown_apart_from_the_backtest_with_a_conclusion(): void
    {
        $d = $this->tested($this->version());
        $screen = fn (LabRuleDraft $x) => Livewire::test(LabRequests::class, ['draftId' => $x->id]);
        $screen($d)->assertDontSee('Exam days')->call('examDays');
        $this->assertSame(0, StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->count(), 'a version that sat no exam never opens the hidden days');
        $this->page($d)->call('start');
        $screen($d)->assertDontSee('Exam days');
        $this->finish(StrategySearch::sole(), true, passed: false);

        $screen($d)->assertSee('Exam days')->assertSee('26 Oct to 24 Dec 2026')->assertSee('−₹900')->call('examDays')->call('examDays')->assertSee('Pricing each exam trade');
        $mine = StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->sole();
        $this->assertSame(['custom', '2026-10-26', '2026-12-24', null], [$mine->period, $mine->from_date->toDateString(), $mine->to_date->toDateString(), $mine->verdict]);
        Artisan::call('strategy:test-runs', ['action' => 'due']);
        $this->assertContains($mine->id, array_column(json_decode(Artisan::output(), true), 'id'), 'Sentinel gets it like any test');
        Artisan::call('strategy:test-runs', ['action' => 'fail', 'id' => $mine->id, 'arg' => 'No prices.']);
        $screen($d)->assertSee('No prices.')->call('examDays');
        $mine = StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->latest('id')->first();
        $this->exam($mine, fn ($i) => $i % 2 ? -400 : 300);
        $before = StrategyTestRun::where('strategy_version_id', $d->strategy_version_id)->sole();

        $this->page($d)->set('again', true)->call('start');
        $this->finish($second = StrategySearch::latest('id')->first(), true, exam: false);
        $this->page($d)->call('save');
        $new = LabRuleDraft::latest('id')->first();
        $this->backtest(StrategyTestRun::where('strategy_version_id', $new->strategy_version_id)->sole(), $new);
        $screen($d)->assertSee('Version 1 lost money on the new days.')->assertSee('Without its 3 best days')->assertSee('See its 42 exam trades');
        $screen($new)->call('examDays');
        $theirs = StrategyTestRun::withChanges()->where(['kind' => StrategyTestRun::EXAM, 'strategy_version_id' => $new->strategy_version_id])->sole();
        $this->exam($theirs, fn ($i) => $i < 3 ? 2000 : ($i % 2 ? -160 : 100));
        $screen($new)->assertSee('Version 2 earned on the new days too, but it is not proven yet.')->assertSee('without the best 3 it would have lost')
            ->assertSee('Against version 1 on the same days')->assertSee('Version 2 earned more and fell less')->assertSee('30 trades on paper')->assertSee('Version 1’s 42 trades');
        $this->assertSame([$before->id], StrategyTestRun::where('strategy_version_id', $d->strategy_version_id)->pluck('id')->all(), 'no query of results sees an exam run');
        $this->assertArrayNotHasKey('2026-10-26', (new \ReflectionMethod(StrategyFamily::class, 'moves'))->invoke(null, collect([$d, $new])), 'the versions are not compared on exam days');

        app(RetireRuleDraft::class)->delete($new, $this->owner);
        $this->assertSame([$mine->id], StrategyTestRun::withChanges()->where('kind', StrategyTestRun::EXAM)->where('status', 'done')->pluck('id')->all(), 'deleting a version takes its exam days along');
    }

    private function exam(StrategyTestRun $run, callable $net): void
    {
        $list = array_map(fn ($i) => ['entry_ms' => $at = CarbonImmutable::parse('2026-10-26 09:20', 'Asia/Kolkata')->addWeekdays($i)->getTimestampMs(), 'conf_ms' => $at, 'side' => 'long', 'net_inr' => $net($i), 'position_exit' => 'time'], range(0, 41));
        File::put($f = "{$this->dir}/r/{$run->id}.json", json_encode(['trades' => 42, 'net_r' => null, 'from_ms' => $list[0]['entry_ms'], 'to_ms' => end($list)['entry_ms'], 'engine' => RuleEngine::version(),
            'day_moves' => ['2026-10-26' => 12.5], 'money' => ['trades' => 42, 'wins' => 21, 'net_inr' => array_sum(array_column($list, 'net_inr'))], 'trade_list' => $list]));
        $this->assertSame(0, Artisan::call('strategy:test-runs', ['action' => 'finish', 'id' => $run->id, 'arg' => $f]), Artisan::output());
    }

    public function test_nothing_survived_is_an_answer_too(): void
    {
        $d = $this->tested($this->version());
        $this->page($d)->call('start');
        $this->finish(StrategySearch::sole(), false);
        $page = $this->page($d)->assertSee('No better version found')->assertSee(self::LEARN)->assertSee('not used, so it stays fresh')->assertDontSee('Save as version')->assertSee('Archive version 1')
            ->assertSee('Version 1 is unchanged')->assertSee('2 of 3 tests made money, but none of them passed the checks')->assertSee('Why the best try was not taken');
        $first = StrategySearch::sole();  // owner 27 Dec 2026: pressed again and again, the same tests ran twice
        $page->call('save')->assertHasErrors('search');
        $page->call('retry')->assertSet('again', true)->assertSee('Back to the last result');
        $groups = array_column(app(SearchDesk::class)->of($d)['space'], 'group', 'id');
        $this->assertNotSame([], array_filter($page->get('on'), fn ($v, $k) => $v !== [] && $groups[$k] === 'trade', ARRAY_FILTER_USE_BOTH));
        $page->call('start')->assertHasNoErrors();
        $this->finish(StrategySearch::latest('id')->first(), false);
        $this->page($d)->assertSee('2 searches and 6 tests from version 1 so far')->call('retry')->assertSee('You ran exactly these 3 tests on the same days')
            ->call('start')->assertHasErrors('search')->call('whole', $first->plan['settings'][0]['id'])->assertDontSee('You ran exactly')->call('start')->assertHasNoErrors();
        $this->assertSame(3, StrategySearch::count(), 'the same values never run twice, other values do');
        app(\App\Domain\Strategy\Actions\RecordSearch::class)->stop(StrategySearch::latest('id')->first());
        $this->page($d)->call('archive')->assertRedirect(route('system.lab-requests'));
        $this->assertNotNull($d->fresh()->archived_at);
    }

    public function test_a_failed_or_stale_search_says_why_and_can_start_again(): void
    {
        $d = $this->tested($this->version());
        $this->page($d)->call('start');
        $this->sentinel('fail', StrategySearch::sole(), 'Only 12 days have prices for this rule, and a search needs 30.');
        $this->page($d)->assertSee('Only 12 days have prices')->call('start')->assertSee('Starting the search');
        $this->sentinel('start', $s = StrategySearch::latest('id')->first());
        $this->travel(3)->hours();
        Artisan::call('strategy:searches', ['action' => 'stale', 'id' => 150]);
        $this->assertSame(SearchStatus::Failed, $s->fresh()->status);
    }

    public function test_a_trade_held_to_expiry_is_searched_and_goes_on_paper_and_waits_for_real_orders(): void
    {
        $ir = $this->version()->ir;  // owner 27 Dec 2026: natural gas ₹4 call and put, held to one day before expiry
        $this->assertFalse(OptionCatalog::held($ir), 'a rule with a closing time is not held');
        $ir['name'] = 'Held to expiry';
        $ir['exit'] = [];
        $ir['position']['exits'] = [['kind' => 'before_expiry_days', 'value' => 1]];
        $this->assertTrue(OptionCatalog::held($ir));
        $d = app(SaveBuiltRule::class)($ir);
        app(DecideRuleDraft::class)->approve($d, $this->owner);
        $d = $this->tested($d->fresh());
        $this->assertStringContainsString('One trade at a time: the next can start once this one has closed.', app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class)->ending($ir)['expiry']);
        // owner 28 Dec 2026, on this page: "I am doing manual optimization why not algo do it"
        $desk = app(SearchDesk::class)->of($d);
        $this->assertSame([90, true, 'expiry'], [$desk['days']['priced'], $desk['held'], array_column($desk['space'], 'now', 'id')['leave'] === '1 day' ? 'expiry' : '']);
        $plan = app(StartSearch::class)->plan($d, $desk['on']);
        $this->assertSame([SearchSpace::config()['held']['mix'], SearchSpace::config()['rounds']['batch']], [$plan['rounds']['mix'], $plan['rounds']['batch']]);
        $page = $this->page($d)->assertSee('90 trading days to begin a trade on')->assertSee('begins a trade on every day')->assertSee('Earn on most expiries')->call('start')->assertHasNoErrors();
        $this->finish($s = StrategySearch::sole(), true, held: ['begins' => 17, 'expiries' => 3]);
        $page->call('$refresh')->assertSee('the average of 17 runs')->assertSee('to begin a trade on, 3 expiries')->assertSee('Save as version 2');
        // owner 28 Dec 2026: "A trade can run intraday, some day, weekly, monthly … true in all market"
        app(\App\Domain\Strategy\Actions\ChangeStrategyStage::class)($d->version, 'nifty', \App\Domain\Strategy\Enums\StrategyStage::Paper, $this->owner);
        $id = BuilderRuleCatalog::PREFIX.$d->strategy_version_id;
        $this->assertStringContainsString('stay open overnight', app(BuilderRuleCatalog::class)->whyNotAutomatable($id, 'nifty', 'INR'), 'no real order for it yet');

        $dir = PaperRecord::dir();
        File::ensureDirectoryExists($dir);
        $file = $dir.'/v'.$d->strategy_version_id.'__nifty.json';
        $ms = fn (string $t) => CarbonImmutable::parse($t, 'Asia/Kolkata')->getTimestampMs();
        File::put($file, json_encode(['unit' => 'inr', 'summary' => ['trades' => 0], 'trades' => [], 'open' => [['conf_ms' => $ms('2026-12-28 10:00'), 'entry_ms' => $ms('2026-12-28 10:00'),
            'at_ms' => $ms('2027-01-06 11:30'), 'side' => 'long', 'net_inr' => 1240, 'legs' => [
                ['n' => 1, 'side' => 'sell', 'kind' => 'CE', 'strike' => 330.0, 'expiry' => '2027-01-22', 'qty' => 500, 'entry' => 4.05, 'exit' => 2.9, 'stopped' => null, 'atm_ref' => 303.5, 'atm_now' => 294.1],
                ['n' => 2, 'side' => 'sell', 'kind' => 'PE', 'strike' => 280.0, 'expiry' => '2027-01-22', 'qty' => 500, 'entry' => 3.95, 'exit' => 9.9, 'stopped' => 'leg_stop', 'atm_ref' => 303.5, 'atm_now' => 278.0]]]]]));
        $open = PaperRecord::open(PaperRecord::read($d->strategy_version_id, 'nifty'));
        $this->assertSame([10, [['name' => 'Sold 330 call', 'prices' => 'entry 4.05, now 2.9', 'gain' => 575.0, 'strike' => 'From strike: price 303.5, 26.5 away. Now 294.1, 35.9 away'],
            ['name' => 'Sold 280 put', 'prices' => 'entry 3.95, exit 9.9', 'gain' => -2975.0, 'strike' => 'From strike: price 303.5, 23.5 away. At close 278, 2 past']]], [$open['day'], $open['legs']]);
        $this->actingAs($this->owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertSee('Open now, day 10')->assertSee('+₹1,240')->assertSee('Since Mon 28 Dec, 10:00')->assertSee('Sold 280 put')->assertSee('−₹2,975')->assertDontSee('goes on with this trade');
        app(\App\Domain\Strategy\Actions\ChangeStrategyStage::class)($d->version, 'nifty', \App\Domain\Strategy\Enums\StrategyStage::Paused, $this->owner);
        $this->actingAs($this->owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertSee('Open when it was paused')->assertSee('goes on with this trade');
        File::delete($file);
    }

    public function test_how_long_a_trade_may_stay_open_is_said_in_days_weeks_and_months(): void
    {
        $this->assertSame(['45 minutes', '1 hour', '2 hours', '1 day', '10 days', '2 weeks', '1 month', '4321 minutes'],
            array_map(OpenFor::words(...), [45, 60, 120, 1440, 14400, 20160, 43200, 4321]));
        $this->assertSame(OpenFor::MAX, app(\App\Domain\StrategyCompiler\Blocks\Vocabulary::class)->block('time_in_trade')['params']['minutes']['max']);
        $ir = $this->version()->ir;
        $say = fn (array $exit) => app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class)->ending(['exit' => $exit] + $ir);
        $for = fn (int $m) => ['block' => 'time_in_trade', 'params' => ['minutes' => $m]];
        $this->assertStringContainsString('it has been open for 2 weeks', $say([$for(20160)])['close']);
        $this->assertStringContainsString('One trade at a time', $say([$for(20160)])['expiry']);
        $this->assertStringNotContainsString('One trade at a time', $say([$for(2880)])['expiry'].$say([$for(20160), ['block' => 'time_exit', 'params' => ['at' => '15:15']]])['expiry']);
        $this->assertStringContainsString('closes after 3 days at the latest', $say([['block' => 'signal_flip', 'params' => []]])['expiry']);
    }

    /** The owner's own rule of 27 Dec 2026: both options sold near ₹4, out 2 days before expiry, a profit lock. */
    public function test_what_he_changes_by_hand_on_a_trade_of_weeks_is_what_the_search_changes(): void
    {
        $leg = fn (string $k) => ['kind' => $k, 'lots' => 2, 'side' => 'sell', 'expiry' => ['rule' => 'month', 'n' => 0], 'strike' => ['rule' => 'premium', 'inr' => 4],
            'exit' => ['then' => 'stay', 'target' => ['unit' => 'pct', 'value' => 80], 'stop' => ['unit' => 'pct', 'value' => 150]]];
        $ir = ['name' => 'Sell ₹4', 'market' => 'mcx_natgas', 'tf' => '15m', 'setup' => [['id' => 't', 'block' => 'at_time', 'params' => ['after_min' => 60, 'tf' => '15m'], 'window' => ['session' => 'mcx_session']]], 'exit' => [],
            'position' => ['legs' => [$leg('CE'), $leg('PE')], 'size' => 'NATGASMINI', 'exits' => [['kind' => 'before_expiry_days', 'value' => 2], ['kind' => 'lock_inr', 'value' => 2000, 'keep' => 1000]],
                'instrument' => 'options', 'underlying' => 'mcx_natgas']] + $this->version()->ir;
        unset($ir['day_limits']);
        $this->assertSame([], app(IrValidator::class)->validate($ir));
        $space = array_column(app(SearchSpace::class)->of($ir), null, 'id');
        $this->assertSame(['premium' => '₹4', 'leave' => '2 days', 'target' => '80%', 'leg' => '150%', 'lock' => '₹2,000 / 1,000', 'hedge' => 'none'],
            array_map(fn ($k) => $space[$k]['now'], array_combine($w = ['premium', 'leave', 'target', 'leg', 'lock', 'hedge'], $w)));
        $this->assertArrayNotHasKey('close', $space);
        $this->assertSame(['₹2', '₹3', '₹4', '₹5', '₹6', '₹8'], array_column($space['premium']['values'], 'label'));
        $this->assertSame(['none', 'options near ₹1', 'options near ₹2'], array_column($space['hedge']['values'], 'label'));
        foreach ($space as $s) {
            foreach ($s['values'] as $i => $v) {
                $rule = SearchSpace::rule($ir, $space, [$s['id'] => $i]);
                $this->assertSame([], app(IrValidator::class)->validate($rule), "{$s['id']} {$v['label']}");
                $this->assertSame($i === $s['at'], app(RuleChanges::class)->between($ir, $rule) === [], "{$s['id']} {$v['label']}");
            }
        }
        $this->assertSame([], array_intersect(['premium', 'leave', 'target', 'lock'], array_column(app(SearchSpace::class)->of($this->version()->ir), 'id')), 'a trade of one day is searched as before');
    }

    private function page(LabRuleDraft $d)
    {
        return Livewire::test(BetterVersion::class, ['draft' => $d->id]);
    }

    private function version(): LabRuleDraft
    {
        $ir = ['name' => 'My straddle'] + json_decode(File::get(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $ir['setup'][0]['window'] = ['from' => '09:20', 'to' => '23:59'];
        $ir['position']['exits'] = [['kind' => 'profit_inr', 'value' => 3000], ['kind' => 'loss_inr', 'value' => 2000]];
        $d = app(SaveBuiltRule::class)($ir);
        app(DecideRuleDraft::class)->approve($d, $this->owner);

        return $d->fresh();
    }

    /** 93 weekdays from 17 June with a price for all but three, all before the hidden days. */
    private function tested(LabRuleDraft $d): LabRuleDraft
    {
        $this->backtest(StrategyTestRun::create(['strategy_version_id' => $d->strategy_version_id, 'market' => 'nifty', 'period' => 'all', 'kind' => StrategyTestRun::OFFICIAL, 'status' => 'queued']), $d);

        return $d->fresh();
    }

    private function backtest(StrategyTestRun $run, LabRuleDraft $d): void
    {
        $list = [];
        for ($i = 0, $day = CarbonImmutable::parse('2026-06-17 09:20', 'Asia/Kolkata'); $i < 93; $i++, $day = $day->addWeekday()) {
            $list[] = ['entry_ms' => $day->getTimestampMs(), 'side' => 'long', 'net_inr' => in_array($i, [20, 40, 60], true) ? null : round(1500 * sin($i * 1.9) - 60), 'position_exit' => 'time'];
        }
        $nets = array_filter(array_column($list, 'net_inr'), fn ($v) => $v !== null);
        File::ensureDirectoryExists($this->dir.'/r');
        File::put($f = "{$this->dir}/r/{$run->id}.json", json_encode(['trades' => 90, 'net_r' => null, 'from_ms' => $list[0]['entry_ms'], 'to_ms' => $day->getTimestampMs(), 'engine' => RuleEngine::version(),
            'money' => ['trades' => 90, 'wins' => count(array_filter($nets, fn ($v) => $v > 0)), 'net_inr' => array_sum($nets)], 'trade_list' => $list]));
        $this->assertSame(0, Artisan::call('strategy:test-runs', ['action' => 'finish', 'id' => $run->id, 'arg' => $f]), Artisan::output());
    }

    private function sentinel(string $action, StrategySearch $s, string $arg = ''): void
    {
        $this->assertSame(0, Artisan::call('strategy:searches', ['action' => $action, 'id' => $s->id, 'arg' => $arg]), Artisan::output());
    }

    /** What publiclab/search.py reports, made small: three tests, the last one wins or loses. */
    private function finish(StrategySearch $s, bool $wins, bool $passed = true, bool $exam = true, ?array $held = null): void
    {
        $this->sentinel('start', $s);
        $k = $s->plan['settings'][0];
        $at = $k['at'] === 2 ? 3 : 2;
        $days = array_map(fn ($i) => CarbonImmutable::parse('2026-06-17')->addWeekdays($i)->toDateString(), range(0, 91));
        $try = fn ($i, $n, $f, $out, $w) => ['c' => [[$k['id'], $i]], 'r' => 1, 'n' => $n, 'f' => $f, 'k' => $out, 'w' => $w];
        File::put($f = StrategySearch::folder().'/x.json', json_encode(['base' => ['net' => -9000, 'fall' => 14000], 'own' => ['days' => 94, 'net' => -7600, 'fall' => 14000, 'left' => [['2026-06-17', 900], ['2026-07-02', 500]]], 'days' => ['from' => '2026-06-17', 'to' => '2026-10-23', 'used' => $days, 'without_price' => 3],
            'tests' => [$try(0, -4000, 15000, 1, 'better'), $try(1, 2000, 9000, 2, 'near'), $try($at, 8200, 6100, ! $wins ? 2 : ($passed ? 9 : 4), ! $wins ? 'near' : ($passed ? '' : 'exam'))], 'rounds' => [3, 0, 0], 'winner' => $wins && $passed ? 2 : null, 'best' => 2, 'flat' => [], 'mixed' => [],
            'lines' => [['id' => $k['id'], 'nets' => array_fill(0, count($k['values']), 100), 'zone' => [1, 3]]], 'months' => [['2026-06', 1200, 10], ['2026-07', -300, 23]], 'big' => 1500, 'calm' => 6700, 'learn' => [[-100, 200], [50, 60]],
            'exam' => $wins && $exam ? ['from' => '2026-10-26', 'to' => '2026-12-24', 'days' => 42, 'base' => -900, 'tries' => [[2, $passed ? 2100 : 400, $passed]], 'series' => [[-10, 40]], 'months' => [['2026-11', 900, 20]]] : null, 'exam_short' => false, 'seconds' => 90, 'engine' => RuleEngine::version()] + ($held ? ['held' => $held] : [])));
        $this->sentinel('finish', $s, $f);
    }
}
