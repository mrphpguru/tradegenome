<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\ExamWindow;
use App\Domain\PublicLab\Support\RuleDraftList;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/**
 * split-guard-1 (owner 1 Jan 2027: "Ensure the raw dataset is strictly isolated with no lookahead bias, keeping training and
 * unseen exam periods completely separate"): a backtest's trades on today's exam days are hidden from every page, and every
 * total is worked out on the learning days, until the strategy's exam is scored (a search's exam, or paper).
 */
class ExamWindowTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-exam-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** A rule backtested with 6 trades before today's exam days (2 won) and 3 on them (all won). */
    private function tested(): array
    {
        $d = LabRuleDraft::create(['file_hash' => str_repeat('e', 64), 'status' => 'pending', 'errors' => [], 'ir' => RuleBlocksTest::londonPullback()]);
        $v = app(DecideRuleDraft::class)->approve($d, $this->owner);
        $w = ExamWindow::window();
        $day = 86_400_000;
        $list = [];
        foreach (range(1, 6) as $k) {
            $list[] = ['entry_ms' => $w['from_ms'] - (10 + $k) * $day, 'exit_ms' => $w['from_ms'] - (10 + $k) * $day + 3_600_000, 'side' => 'long', 'exit_kind' => $k <= 2 ? 'target' : 'stop', 'r' => $k <= 2 ? 2.0 : -1.0];
        }
        foreach (range(1, 3) as $k) {
            $list[] = ['entry_ms' => $w['from_ms'] + $k * $day, 'exit_ms' => $w['from_ms'] + $k * $day + 3_600_000, 'side' => 'long', 'exit_kind' => 'target', 'r' => 3.0];
        }
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
        app(RecordTestRun::class)->finish($run, ['trades' => 9, 'net_r' => 9.0, 'win_pct' => 55.6, 'sealed' => ['trades' => 3, 'net_r' => 9.0], 'from_ms' => $list[5]['entry_ms'], 'to_ms' => $w['to_ms'], 'trade_list' => $list]);

        return [$d->fresh(), $v, $run->fresh()];
    }

    public function test_the_exam_days_are_todays_sealed_days(): void
    {
        $w = ExamWindow::window(\Carbon\CarbonImmutable::parse('2027-01-01 12:00', 'Asia/Kolkata'));
        $this->assertSame(['2026-10-31', '2026-12-30'], [$w['from'], $w['to']]);  // 61 days before yesterday, as Sentinel's bench.windows
    }

    public function test_a_backtests_exam_days_stay_hidden_until_the_exam_is_scored(): void
    {
        [$d, $v, $run] = $this->tested();
        $this->assertTrue(ExamWindow::hides($run));
        $this->assertCount(6, TestRunTrades::rows($run));
        $t = TestRunTrades::tested($run);
        $this->assertSame([6, 0.0, 33.3, 3], [$t['trades'], $t['net_r'], $t['win_pct'], $t['exam_hidden']['trades']]);
        $this->assertNull($t['sealed'] ?? null, "the bench's own last-2-months figure is hidden too");
        $this->assertSame(0.0, (float) RuleDraftList::result($run, $d->ir)['net']);
        $this->assertCount(6, TestRunTrades::byDay($run, $d->ir)['trades']);
        Livewire::actingAs($this->owner)->test(LabRequests::class, ['draftId' => $d->id])->assertSee('Exam days hidden')->assertSee('3 trades on those days are kept back');

        // paper scores them: every trade shows
        app(ChangeStrategyStage::class)($v, 'xau', StrategyStage::Paper, $this->owner);
        $this->assertFalse(ExamWindow::hides($run));
        $this->assertCount(9, TestRunTrades::rows($run));
        $this->assertSame(9.0, (float) RuleDraftList::result($run, $d->ir)['net']);  // 0 + 3 x 3
        Livewire::actingAs($this->owner)->test(LabRequests::class, ['draftId' => $d->id])->assertDontSee('Exam days hidden');
    }

    public function test_a_finished_search_that_sat_the_exam_unhides_them_and_the_scorer_always_sees_them(): void
    {
        [$d, $v, $run] = $this->tested();
        $this->assertCount(9, ExamWindow::scoring('search plan', fn () => TestRunTrades::rows($run)));
        $this->assertCount(6, TestRunTrades::rows($run), 'back to hidden after the scorer');
        $log = array_map(fn ($l) => json_decode($l, true), file(storage_path('bot-sentinel/logs/exam-access.jsonl'), FILE_IGNORE_NEW_LINES));
        $this->assertSame(['laravel', 'search plan', 'scored'], [$log[0]['side'], $log[0]['who'], $log[0]['action']]);

        $w = ExamWindow::window();
        StrategySearch::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'status' => 'done', 'plan' => [], 'tests' => 1,
            'learn_from' => '2026-01-08', 'learn_to' => $w['from'], 'exam_from' => $w['from'], 'exam_to' => $w['to'], 'result' => ['exam' => ['base' => 5]]]);
        ExamWindow::forget();
        $this->assertFalse(ExamWindow::hides($run));
        $this->assertCount(9, TestRunTrades::rows($run));
    }

    public function test_days_after_a_used_exam_stay_sealed_and_a_later_version_has_no_clean_exam(): void
    {
        // split-rule-1 (owner 1 Jan 2027): one final evaluation, no rule changes from its result
        [$d, $v, $run] = $this->tested();
        $w = ExamWindow::window();
        $usedTo = \Carbon\CarbonImmutable::parse($w['from'])->addDays(1)->toDateString();  // the exam used the first two exam days only
        StrategySearch::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'status' => 'done', 'plan' => [], 'tests' => 1,
            'learn_from' => '2026-01-08', 'learn_to' => $w['from'], 'exam_from' => $w['from'], 'exam_to' => $usedTo, 'result' => ['exam' => ['base' => 5]], 'finished_at' => now()->addMinute()]);
        ExamWindow::forget();
        $h = ExamWindow::hidden($run);
        $this->assertSame(\Carbon\CarbonImmutable::parse($usedTo)->addDay()->toDateString(), $h['from'], 'the days after the used exam stay sealed');
        $this->assertCount(7, TestRunTrades::rows($run));  // 6 learning + the one trade on the used days
        $this->assertNull(ExamWindow::madeAfter($v), 'the version the exam was taken on is not "made after"');

        $this->travel(5)->minutes();
        $later = \App\Domain\Strategy\Models\StrategyVersion::create(['strategy_id' => $v->strategy_id, 'version_number' => 2, 'ir' => $v->ir, 'status' => $v->status] + array_intersect_key($v->getAttributes(), array_flip(['compiled_hash', 'ir_hash', 'created_by'])));
        $this->assertSame($usedTo, ExamWindow::madeAfter($later)['to']);
        $this->assertStringContainsString('No clean exam for this version', \Illuminate\Support\Facades\Blade::render('<x-tg.exam-hidden :after="$a" />', ['a' => ExamWindow::madeAfter($later)]));
    }

    public function test_an_exam_run_is_never_hidden(): void
    {
        [, , $run] = $this->tested();
        $run->forceFill(['kind' => StrategyTestRun::EXAM])->save();
        $this->assertFalse(ExamWindow::hides($run->fresh()));
    }
}
