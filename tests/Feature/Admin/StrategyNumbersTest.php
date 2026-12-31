<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Livewire\Admin\StrategyNumbers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** The full numbers table on a strategy's screen (owner 26 Dec 2026), with the margin as the starting capital. */
class StrategyNumbersTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = 86_400_000;

    private User $owner;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-num-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir);
        $this->owner = User::factory()->create(['is_super_admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Four trades: +3,000, −1,000, −1,000, +500 after charges; the biggest margin 2,00,000. */
    private function straddle(bool $margins = true): StrategyTestRun
    {
        $ir = json_decode(File::get(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $d = LabRuleDraft::create(['file_hash' => 'x', 'status' => 'pending', 'errors' => [], 'ir' => $ir]);
        app(DecideRuleDraft::class)->approve($d, $this->owner);
        $t0 = 1_766_000_000_000;
        $list = [];
        foreach ([[3000, 200000], [-1000, 190000], [-1000, 180000], [500, 150000]] as $i => [$net, $m]) {
            $list[] = ['entry_ms' => $t0 + $i * self::DAY, 'conf_ms' => $t0 + $i * self::DAY, 'side' => 'long', 'status' => $net > 0 ? 'win' : 'loss', 'net_inr' => $net,
                'charges_inr' => 100, 'legs' => [['side' => 'sell', 'kind' => 'CE', 'entry' => 100, 'n' => 1]]] + ($margins ? ['margin_inr' => $m] : []);
        }
        $run = StrategyTestRun::create(['strategy_version_id' => $d->fresh()->strategy_version_id, 'market' => 'nifty', 'period' => 'all', 'kind' => 'official', 'status' => 'queued']);
        app(RecordTestRun::class)->finish($run, ['trades' => 4, 'net_r' => null, 'win_pct' => 50, 'from_ms' => $t0, 'to_ms' => $t0 + 365 * self::DAY, 'trade_list' => $list,
            'money' => ['trades' => 4, 'wins' => 2, 'net_inr' => 1500, 'charges_inr' => 400]]);

        return $run->fresh();
    }

    public function test_the_largest_margin_is_the_starting_capital_and_every_number_follows(): void
    {
        $run = $this->straddle();
        Livewire::actingAs($this->owner)->test(StrategyNumbers::class, ['run' => $run->id])
            ->assertViewHas('n', function (array $n) {
                $this->assertSame([200000.0, 201500.0, 2, 2, 2], [$n['start'], $n['final'], $n['wins'], $n['losses'], $n['losing_run']]);
                $this->assertEqualsWithDelta(0.75, $n['return_pct'], 1e-9);
                $this->assertEqualsWithDelta(0.75, $n['yearly_pct'], 1e-9);
                $this->assertEqualsWithDelta(-2000, $n['fall'], 1e-9);
                $this->assertEqualsWithDelta(-100 * 2000 / 203000, $n['fall_pct'], 1e-9);
                $this->assertEqualsWithDelta(0.75 / (100 * 2000 / 203000), $n['return_to_fall'], 1e-9);
                $this->assertEqualsWithDelta(1.75, $n['profit_factor'], 1e-9);

                return $n['per_trade'] === 375.0 && $n['avg_win'] === 1750.0 && $n['avg_loss'] === -1000.0 && $n['costs'] === 400.0;
            })
            ->assertSee('₹2,00,000')->assertSee('+0.8%')->assertSee('our estimate at today')
            ->set('capital', '4,00,000')->assertViewHas('n', fn ($n) => $n['start'] === 400000.0)->assertDontSee('more than this amount')
            ->set('capital', '1,00,000')->assertSee('One trade needed ₹2,00,000 of margin, more than this amount.')
            ->call('useMargin')->assertViewHas('n', fn ($n) => $n['start'] === 200000.0);
    }

    public function test_an_older_test_asks_sentinel_for_the_margins_once_and_shows_rupees_meanwhile(): void
    {
        $jobs = new class extends BuilderJobs
        {
            public array $asked = [];

            public ?array $answer = null;

            public function margins(int $run, array $legs, string $underlying, int $user): ?array
            {
                $this->asked[] = [count($legs), $underlying, array_keys($legs[0][0])];

                return ['job' => 'j1'];
            }

            public function result(string $id): ?array
            {
                return $this->answer;
            }
        };
        $this->app->instance(BuilderJobs::class, $jobs);
        $run = $this->straddle(false);
        $c = Livewire::actingAs($this->owner)->test(StrategyNumbers::class, ['run' => $run->id])->assertSee('Working out the margin…')->assertSee('+₹1,750')->assertDontSee('Final capital')
            ->call('tick')->assertSee('Working out the margin…');
        $jobs->answer = ['ok' => true, 'margins' => [null, 220304.4, 210000]];
        $c->call('tick')->assertSee('Final capital')->assertSee('₹2,20,304')->assertDontSee('Working out');
        $this->assertSame([[4, 'nifty', ['side', 'kind', 'entry']]], $jobs->asked);
        $jobs->answer = ['ok' => false, 'why' => 'x'];
        Livewire::actingAs($this->owner)->test(StrategyNumbers::class, ['run' => $run->id])->call('tick')->assertSee('Type an amount to see the return');
    }

    public function test_the_strategy_screen_opens_the_trades_from_its_counts_and_folds_the_rule(): void
    {
        $run = $this->straddle();
        $d = LabRuleDraft::first();
        $this->actingAs($this->owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('See all 4 trades')->assertSee('See the 2 winning trades')->assertSee('See the 2 losing trades')
            ->assertSee("only: 'loss'")->assertSee('$el.parentElement.clientWidth', false)->assertDontSee('CoinDCX');
        $this->actingAs(User::factory()->create())->get('/admin/system/lab-requests?draft='.$d->id)->assertForbidden();
    }

    public function test_the_period_is_the_days_our_option_prices_cover(): void
    {
        $run = $this->straddle();
        $res = $run->result;
        $t0 = $res['trade_list'][0]['entry_ms'];
        $gone = fn (int $day) => ['entry_ms' => $t0 + $day * self::DAY, 'side' => 'long', 'status' => null, 'net_inr' => null, 'why' => 'leg 1: no stored chain'];
        // 60 unpriced days before the first trade, one between the trades' days, five after the last
        $res['trade_list'] = [...array_map($gone, range(-60, -1)), ...$res['trade_list'], ...array_map($gone, range(4, 8))];
        $res['trade_list'][62] = ['net_inr' => null] + $res['trade_list'][62];
        $res['from_ms'] = $t0 - 60 * self::DAY;
        $run->forceFill(['result' => $res])->save();

        $got = \App\Domain\Strategy\Support\TestRunTrades::tested($run->fresh());
        $day = fn (int $ms) => \Carbon\CarbonImmutable::createFromTimestampMs($ms)->timezone('Asia/Kolkata')->startOfDay();
        $this->assertSame([$day($t0)->getTimestampMs(), $day($t0 + 4 * self::DAY)->getTimestampMs(), 69, 66],
            [$got['from_ms'], $got['to_ms'], $got['asked_days'], $got['missed_days']]);
        Livewire::actingAs($this->owner)->test(StrategyNumbers::class, ['run' => $run->id])
            ->assertViewHas('n', fn ($n) => $n['per_week'] === 3.0 && abs($n['yearly_pct']) > 1.25)
            ->assertSee('66 of 69 days had no usable option prices');
    }

    /** Owner 31 Dec 2026: "when click on paper it must display paper matrix and when live it must display live matrix". */
    public function test_paper_and_live_show_the_same_numbers_from_their_own_trades_on_the_backtests_capital(): void
    {
        $run = $this->straddle();
        $d = LabRuleDraft::first();
        $v = $run->strategy_version_id;
        $url = '/admin/system/lab-requests?draft='.$d->id;
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('aria-label="Backtest result"', false)->assertSee("showStage('paper')", false);
        $this->get($url.'&stage=paper')->assertOk()->assertSee('This version has not been on paper yet.')->assertDontSee('Starting capital');
        $this->get($url.'&stage=live')->assertOk()->assertSee('No live trade yet: no real money has been used by this version.')->assertDontSee('Starting capital');

        $t0 = 1_798_431_000_000;
        $leg = ['side' => 'sell', 'kind' => 'CE', 'strike' => 25250.0, 'qty' => 65, 'entry' => 73.55, 'exit' => 92.35, 'stopped' => 'leg_stop'];
        $paper = ['unit' => 'inr', 'since' => '2026-12-27T14:57:38+00:00', 'updated_at' => '2026-12-30T08:46:14+00:00', 'open' => [],
            'trades' => array_map(fn ($i, $net) => ['entry_ms' => $t0 + $i * self::DAY, 'conf_ms' => $t0 + $i * self::DAY, 'side' => 'long', 'net_inr' => $net, 'charges_inr' => 100, 'position_exit' => 'leg_stops', 'legs' => [$leg]], [0, 1, 2], [-2000, -1000, 1500])];
        File::ensureDirectoryExists($this->dir.'/bot-sentinel/strategy-paper');
        File::put($this->dir.'/bot-sentinel/strategy-paper/v'.$v.'__nifty.json', json_encode($paper));
        Livewire::actingAs($this->owner)->test(StrategyNumbers::class, ['run' => $run->id, 'stage' => 'paper'])
            ->assertViewHas('n', fn (array $n) => [$n['start'], $n['net'], $n['trades'], $n['wins'], $n['losses'], $n['losing_run'], $n['fall'], $n['costs']] === [200000.0, -1500.0, 3, 1, 2, 2, -3000.0, 300.0])
            ->assertSee('On paper')->assertSee('after a month')->assertDontSee('trades a week')->assertSee("run-trades-paper-{$run->id}", false);
        $this->get($url.'&stage=paper')->assertSee('−₹1,500')->assertSee('33%')->assertSee('3 of 30 trades: too few to judge yet.')->assertSee('· on paper · 3 trades')->assertSee('Leg stops')
            ->assertSee('/story/'.$v.'/'.$t0.'?market=nifty', false);

        // the leg trader keeps its dry runs beside the real trades: only real money is live
        $order = fn (string $side, float $avg) => ['side' => $side, 'filled' => 65, 'avg' => $avg];
        $trade = ['id' => 'La', 'key' => "v{$v}|{$t0}", 'real' => false, 'version_id' => $v, 'market' => 'nifty', 'state' => 'closed', 'opened_ms' => $t0, 'done_ms' => $t0 + 600_000,
            'money' => ['net_inr' => 740.0, 'charges_inr' => 40.0], 'legs' => [['side' => 'sell', 'kind' => 'CE', 'strike' => 25250.0, 'qty' => 65, 'orders' => [$order('sell', 80), $order('buy', 68)]]]];
        File::ensureDirectoryExists($this->dir.'/bot-sentinel/legs/trades');
        File::put($this->dir.'/bot-sentinel/legs/trades/La.json', json_encode($trade));
        $this->get($url.'&stage=live')->assertSee('No live trade yet');
        File::put($this->dir.'/bot-sentinel/legs/trades/Lb.json', json_encode(['id' => 'Lb', 'real' => true] + $trade));
        $this->get($url.'&stage=live')->assertDontSee('No live trade yet')->assertSee('+₹740')->assertSee('Live with real money, after charges')->assertSee('entry 80, exit 68')->assertSee('Starting capital');
        $this->get($url)->assertSee('aria-label="Backtest result"', false)->assertSee('+₹1,500');
    }

    /** Owner 31 Dec 2026, on the On paper list: "Give matrics what it is doing. How diff. Number of trade must be clickable". */
    public function test_the_on_paper_list_shows_paper_beside_the_backtest_and_opens_its_trades(): void
    {
        $run = $this->straddle();
        $d = LabRuleDraft::first();
        app(\App\Domain\Strategy\Actions\ChangeStrategyStage::class)($d->version, 'nifty', \App\Domain\Strategy\Enums\StrategyStage::Paper, $this->owner);
        $list = '/admin/system/lab-requests?status=paper';
        $this->actingAs($this->owner)->get($list)->assertOk()->assertSee('Nothing has closed yet, so there is nothing to compare.')->assertSee("See the 4 backtest trades")->assertDontSee('paper trades"', false);
        $t0 = 1_798_431_000_000;
        $leg = ['side' => 'sell', 'kind' => 'CE', 'strike' => 25250.0, 'qty' => 65, 'entry' => 73.55, 'exit' => 60.0];
        $open = ['conf_ms' => $t0 + 3 * self::DAY, 'entry_ms' => $t0 + 3 * self::DAY, 'side' => 'long', 'at_ms' => $t0 + 4 * self::DAY, 'net_inr' => 880.0, 'legs' => [$leg + ['stopped' => null]]];
        File::ensureDirectoryExists($this->dir.'/bot-sentinel/strategy-paper');
        File::put($this->dir.'/bot-sentinel/strategy-paper/v'.$run->strategy_version_id.'__nifty.json', json_encode(['unit' => 'inr', 'since' => '2026-12-27T14:57:38+00:00', 'updated_at' => '2026-12-30T08:46:14+00:00', 'open' => [$open],
            'trades' => array_map(fn ($i, $net) => ['entry_ms' => $t0 + $i * self::DAY, 'side' => 'long', 'net_inr' => $net, 'legs' => [$leg]], [0, 1, 2, 3], [-2000, -1000, 1500, -500])]));
        // 4 trades, −2,000, 25% won, −500 a trade; the backtest: +1,500, 50% won, +375 a trade
        $this->get($list)->assertSee('See the 4 paper trades')->assertSeeInOrder(['Average a trade', '−₹500', '+₹375', '−₹875'])->assertSeeInOrder(['Won', '25%', '50%', '−25 pts'])
            ->assertSee('1 trade open now, day 2')->assertSee('+₹880')->assertSee('Sold 25,250 call')->assertSee('/story/'.$run->strategy_version_id.'/'.$open['conf_ms'].'?market=nifty', false)
            ->assertSee('run-trades-paper-'.$run->id, false)->assertSee('4 of 30 trades: too few to judge yet.');
        $this->get('/admin/system/lab-requests')->assertDontSee('Average a trade');
    }
}
