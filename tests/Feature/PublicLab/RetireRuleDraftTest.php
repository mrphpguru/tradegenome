<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\ImportRuleDraft;
use App\Domain\PublicLab\Actions\RetireRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraftDeletion;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** Archive, restore and delete any strategy of the rule drafts list (mockup 124, owner 26 Dec 2026). */
class RetireRuleDraftTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-retire-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** An approved rule with a finished backtest, on paper with 6 trades, and every file Sentinel writes for it. */
    private function onPaper(string $name = 'Paper rule'): LabRuleDraft
    {
        $d = LabRuleDraft::create(['file_hash' => hash('sha256', $name), 'status' => 'pending', 'errors' => [], 'source_url' => 'https://youtu.be/'.md5($name),
            'ir' => ['name' => $name] + RuleBlocksTest::londonPullback()]);
        $v = app(DecideRuleDraft::class)->approve($d, $this->owner);
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
        app(RecordTestRun::class)->finish($run, ['trades' => 24, 'net_r' => -7.7, 'win_pct' => 37.5, 'verdict' => 'did_not_hold_up']);
        app(ChangeStrategyStage::class)($v, 'xau', StrategyStage::Paper, $this->owner);
        $this->store(TestRunTrades::file($run->id), []);
        $this->store(storage_path("bot-sentinel/strategy-paper/v{$v->id}__xau.json"), ['summary' => ['trades' => 6]]);
        $this->store(storage_path('bot-sentinel/public-bench/'.$v->ir['key'].'__xau.json'), ['ir_hash' => $v->ir_hash]);

        return $d->fresh();
    }

    private function store(string $file, array $body): void
    {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode($body));
    }

    private function realTrade(StrategyVersion $v): int
    {
        return DB::table('strategy_executions')->insertGetId(['user_id' => $this->owner->id, 'strategy_version_id' => $v->id, 'symbol' => 'XAUUSDT', 'market' => 'crypto',
            'direction' => 'long', 'status' => 'closed', 'planned_at' => now(), 'realized_pnl' => 250]);
    }

    private function files(): array
    {
        return collect(File::allFiles(storage_path('bot-sentinel')))->map->getRelativePathname()->sort()->values()->all();
    }

    private function page()
    {
        return Livewire::actingAs($this->owner)->test(LabRequests::class);
    }

    public function test_archive_stops_paper_keeps_everything_and_restore_brings_it_back_with_paper_stopped(): void
    {
        $d = $this->onPaper();
        $v = $d->version;
        $page = $this->page()->call('archive', $d->id)->assertSee('Archive “Paper rule”?')->assertSee('its 6 paper trades');
        $this->assertNull($d->fresh()->archived_at, 'a strategy on paper is asked about first');

        $page->call('archive', $d->id)->assertSee('Archived. Paper trading stopped.')->assertSee('Undo')->assertDontSee('>Paper rule<', false)
            ->call('show', 'arch')->assertSee('>Paper rule<', false)->assertSee('Restore');
        $this->assertSame(StrategyStage::Paused, StrategyStageChange::current($v->id, 'xau')->stage);
        $this->assertSame([1, 1, 4], [StrategyVersion::count(), StrategyTestRun::count(), count($this->files())]);
        $this->assertFileDoesNotExist(DecideRuleDraft::exportFile($v), 'Sentinel no longer lists it');
        $this->assertSame(DecideRuleDraft::exportFile($v, archived: true), DecideRuleDraft::exportPath($v));
        $this->assertNotNull($v->strategy->fresh()->archived_at, 'not offered for new trades');

        $page->call('restore', $d->id)->assertSee('Restored.')->call('show', '')->assertSee('>Paper rule<', false);
        $this->assertFileExists(DecideRuleDraft::exportFile($v));
        $this->assertNull($v->strategy->fresh()->archived_at);
        $this->assertSame(StrategyStage::Paused, StrategyStageChange::current($v->id, 'xau')->stage);
    }

    public function test_an_archived_rule_can_not_be_worked_on_until_it_is_restored(): void
    {
        $d = LabRuleDraft::create(['file_hash' => str_repeat('a', 64), 'status' => 'pending', 'errors' => [], 'ir' => RuleBlocksTest::londonPullback()]);
        $this->page()->call('archive', $d->id)->assertSee('Archived.')->assertDontSee('Paper trading stopped')
            ->set('draftId', $d->id)->assertSee('Restore')->call('decide', 'approve')->assertHasErrors('draft');
        $this->expectException(InvalidArgumentException::class);  // the same from Telegram
        app(DecideRuleDraft::class)->approve($d->fresh(), $this->owner);
    }

    public function test_delete_removes_the_rule_its_tests_and_its_paper_record_and_keeps_one_line(): void
    {
        $other = $this->onPaper('Other rule');
        $before = $this->files();
        $d = $this->onPaper();
        $page = $this->page()->call('askDelete', $d->id)->assertSee('Delete “Paper rule”?')->assertSee('The rule, its backtests and its 6 paper trades.')
            ->assertSee('Paper trading stops')->assertDontSee('Your real trades stay');
        $page->call('delete', $d->id)->assertSee('Deleted.')->call('delete', $d->id)->assertOk()->assertDontSee('>Paper rule<', false)->assertSee('>Other rule<', false);

        $this->assertSame([1, 1, 1, 1, 1], [LabRuleDraft::count(), StrategyVersion::count(), Strategy::count(), StrategyTestRun::count(), StrategyStageChange::count()]);
        // both rules share the sample's key: the bench file on disk was the deleted rule's, the other's own files stay
        $this->assertSame(array_values(array_filter($before, fn ($f) => ! str_contains($f, 'public-bench'))), $this->files());
        $line = LabRuleDraftDeletion::sole();
        $this->assertSame(['Paper rule', 24, 6, 0, $this->owner->id], [$line->name, $line->result['trades'], $line->paper_trades, $line->real_trades, $line->deleted_by]);
        $page->call('askDelete', $d->id)->assertSee('It is already deleted.');
        $this->assertNotNull($other->fresh());
    }

    public function test_delete_never_touches_real_trades(): void
    {
        $d = $this->onPaper();
        $v = $d->version;
        $trade = $this->realTrade($v);
        $row = (array) DB::table('strategy_executions')->find($trade);
        $this->page()->call('askDelete', $d->id)->assertSee('Your real trades stay')->assertSee('1 trade in your journal')->call('delete', $d->id)->assertSee('Deleted.');

        $this->assertSame($row, (array) DB::table('strategy_executions')->find($trade));
        $this->assertSame('Paper rule', $v->fresh()->strategy->name);
        $this->assertFalse($v->fresh()->is_active);
        $this->assertNotNull($v->strategy->fresh()->archived_at);
        $this->assertSame([0, 0, []], [LabRuleDraft::count(), StrategyTestRun::count(), $this->files()]);
        $this->assertSame([1, $v->id], [LabRuleDraftDeletion::sole()->real_trades, LabRuleDraftDeletion::sole()->strategy_version_id]);
    }

    public function test_every_journal_table_that_points_at_a_version_keeps_it(): void
    {
        $tables = collect(DB::select("select name from sqlite_master where type = 'table'"))->pluck('name')
            ->filter(fn ($t) => \Illuminate\Support\Facades\Schema::hasColumn($t, 'strategy_version_id'))->sort()->values()->all();
        $this->assertSame(['behavioral_signals', 'execution_groups', 'execution_reviews', 'lab_rule_draft_deletions', 'lab_rule_drafts', 'strategy_executions',
            'strategy_searches', 'strategy_stage_changes', 'strategy_test_runs', 'trade_plans'], $tables, 'a new table on strategy_versions: add it to RetireRuleDraft::JOURNAL if it is the owner\'s own record');
    }

    public function test_a_rule_two_drafts_share_stays_for_the_other_one(): void
    {
        $d = $this->onPaper();
        $copy = LabRuleDraft::create(['file_hash' => str_repeat('b', 64), 'ir' => $d->ir, 'errors' => [], 'status' => 'pending']);
        app(DecideRuleDraft::class)->approve($copy, $this->owner);
        $retire = app(RetireRuleDraft::class);
        $this->assertSame($d->strategy_version_id, $copy->fresh()->strategy_version_id);

        $retire->archive($d);
        $this->assertSame(StrategyStage::Paper, StrategyStageChange::current($d->strategy_version_id, 'xau')->stage);
        $this->page()->call('askDelete', $copy->id)->assertSee('Another draft uses the same rule')->call('delete', $copy->id);
        $this->assertSame([1, 1, 4], [StrategyVersion::count(), StrategyTestRun::count(), count($this->files())]);
        $this->assertSame(StrategyStage::Paused, StrategyStageChange::current($d->strategy_version_id, 'xau')->stage, 'only the archived draft is left');
        $retire->delete($d->fresh());
        $this->assertSame([0, 0, []], [StrategyVersion::count(), Strategy::count(), $this->files()]);
    }

    public function test_a_request_never_brings_a_deleted_video_back_but_the_owner_can(): void
    {
        $d = $this->onPaper();
        app(RetireRuleDraft::class)->delete($d);
        $file = fn (?int $request) => json_encode(['draft_version' => 1, 'url' => $d->source_url, 'request_id' => $request, 'ir' => $d->ir]);
        $this->assertSame('Paper rule', app(ImportRuleDraft::class)($file(null))->ir['name']);
        $this->expectExceptionMessage('Deleted by the owner on');
        app(ImportRuleDraft::class)($file(7));
    }

    public function test_the_same_rule_can_be_built_and_approved_again_after_a_delete(): void
    {
        $d = $this->onPaper();
        $this->realTrade($d->version);
        app(RetireRuleDraft::class)->delete($d);
        $again = LabRuleDraft::create(['file_hash' => str_repeat('c', 64), 'ir' => $d->ir, 'errors' => [], 'status' => 'pending']);
        $v = app(DecideRuleDraft::class)->approve($again, $this->owner);
        $this->assertTrue($v->is_active);
        $this->assertNull($v->strategy->archived_at);
        $this->assertFileExists(DecideRuleDraft::exportFile($v));
    }

    public function test_a_test_that_finishes_after_its_strategy_was_deleted_leaves_no_file(): void
    {
        $file = TestRunTrades::file(99);
        $this->store($file, []);
        $this->artisan('strategy:test-runs', ['action' => 'finish', 'id' => 99, 'arg' => $file])->assertFailed();
        $this->assertFileDoesNotExist($file);
    }

    public function test_delete_needs_the_question_first(): void
    {
        $d = $this->onPaper();
        $this->page()->call('delete', $d->id)->assertStatus(422);
        $this->assertNotNull($d->fresh());
    }
}
