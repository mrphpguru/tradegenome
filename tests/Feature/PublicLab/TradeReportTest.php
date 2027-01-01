<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\ExamWindow;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\TradeReport;
use App\Livewire\Admin\LabRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** Phase 1 trade report (owner 1 Jan 2027): every trade's entry time, side, level and outcome, learning days only. */
class TradeReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_report_reads_the_learning_days_only_and_names_where_it_loses(): void
    {
        $dir = sys_get_temp_dir().'/tg-report-'.uniqid();
        File::ensureDirectoryExists($dir);
        $this->app->useStoragePath($dir);
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = LabRuleDraft::create(['file_hash' => str_repeat('f', 64), 'status' => 'pending', 'errors' => [], 'ir' => RuleBlocksTest::londonPullback()]);
        $v = app(DecideRuleDraft::class)->approve($d, $owner);
        $w = ExamWindow::window();
        $day = 86_400_000;
        $list = [];
        foreach (range(1, 10) as $k) {  // 5 order-block losers, 5 New York high winners
            $ob = $k <= 5;
            $t0 = $w['from_ms'] - (20 + $k) * $day + 3_600_000;
            $list[] = ['entry_ms' => $t0, 'exit_ms' => $t0 + ($ob ? 5 : 45) * 60_000, 'side' => $ob ? 'short' : 'long', 'exit_kind' => $ob ? 'stop' : 'target',
                'r' => $ob ? -1.1 : 2.9, 'level' => $ob ? 'the untouched order block (5m)' : 'the previous New York 08:30–15:30 high', 'mfe_r' => $ob ? 0.2 : 3.0,
                'ctx_session' => 'newyork', 'ctx_session_move' => $ob ? 'against' : 'with', 'ctx_candle_atr' => $ob ? 0.5 : 1.2, 'ctx_trend' => 'with', 'ctx_vol' => 'normal'];
        }
        $list[] = ['entry_ms' => $w['from_ms'] + $day, 'exit_ms' => $w['from_ms'] + $day + 60_000, 'side' => 'long', 'exit_kind' => 'target', 'r' => 3.0, 'level' => 'x', 'mfe_r' => 3.0];
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
        app(RecordTestRun::class)->finish($run, ['trades' => 11, 'net_r' => 12.0, 'win_pct' => 54.5, 'from_ms' => $list[9]['entry_ms'], 'to_ms' => $w['to_ms'], 'trade_list' => $list]);

        $r = TradeReport::of($run->fresh());
        $this->assertSame([10, 9.0, 50, 1, true], [$r['trades'], $r['net_r'], $r['won'], $r['hidden'], $r['recorded']]);
        $this->assertSame(['The previous New York high', 'The untouched order block'], array_column($r['splits']['Level or zone'], 'key'));
        $this->assertSame(-5.5, $r['worst']['r']);
        $this->assertSame(['Stopped', 'Target hit'], array_column($r['splits']['How it ended'], 'key'));
        $this->assertSame(['Against the New York move', 'With the New York move'], array_column($r['splits']["Last session's move"], 'key'));  // trade-context-1
        $this->assertSame(['0.8–1.5 ATR', 'Small, under 0.8 ATR'], array_column($r['splits']['Reaction candle size'], 'key'));
        $this->assertTrue($r['context']);

        // an older run: its levels come from the extras file beside it
        $old = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => '3m', 'kind' => 'explore', 'status' => 'queued']);
        $bare = array_map(fn ($t, $i) => ['conf_ms' => $t['entry_ms'] - 60_000] + array_diff_key($t, ['level' => 1, 'mfe_r' => 1]), $list, array_keys($list));
        app(RecordTestRun::class)->finish($old, ['trades' => 11, 'net_r' => 12.0, 'win_pct' => 54.5, 'from_ms' => $list[9]['entry_ms'], 'to_ms' => $w['to_ms'], 'trade_list' => $bare]);
        $this->assertFalse(TradeReport::of($old->fresh())['recorded']);
        File::ensureDirectoryExists(storage_path('bot-sentinel/strategy-test-runs'));
        File::put(storage_path('bot-sentinel/strategy-test-runs/run-'.$old->id.'-extras.json'), json_encode(['trades' => [(string) $bare[0]['conf_ms'] => ['level' => 'order block 5118.52–5128.2', 'mfe_r' => 0.2]]]));
        $this->assertSame('Order block', collect(TradeReport::of($old->fresh())['list'])->firstWhere('level', 'Order block')['level'] ?? null);

        // paper shows the exam days everywhere else; the report still never reads them
        app(ChangeStrategyStage::class)($v, 'xau', StrategyStage::Paper, $owner);
        $this->assertSame(10, TradeReport::of($run->fresh())['trades']);
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->set('shownStage', 'backtest')->assertSee('Why it wins, why it loses')->assertSee('Loses most');
        File::deleteDirectory($dir);
    }
}
