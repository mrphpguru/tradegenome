<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\LabHome;
use App\Livewire\PublicLab\StrategyPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

// Contract v9 (owner 13 Dec 2026, backtest queue): a strategy tested by the queue but not on paper, and one in the queue.
class LabQueueTestPagesTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishLab();
        $gold = json_decode(File::get($this->labDir.'/strategy/asiafvg__gold.json'), true);
        $tested = array_replace($gold, [
            'v' => 9, 'id' => 'ema-pullback', 'name' => 'EMA pullback 15M', 'status' => 'tested', 'on_paper' => false,
            'market' => ['key' => 'silver', 'name' => 'Silver', 'venue' => 'coindcx'], 'cover' => null, 'gallery' => [],
            'backtest' => ['trades' => 61, 'wins' => 21, 'win_pct' => 34.4, 'net_r' => -9.5, 'worst_losing_streak' => 9, 'fees_included' => true],
            'paper' => ['stats' => ['trades' => 0], 'since_ms' => null, 'trades' => [], 'what_if' => null],
            'verdict' => ['code' => 'did_not_hold_up', 'words' => 'Lost after fees', 'basis' => 'net -9.5 R after fees, behind 71 % of random runs'],
            'random_beaten_pct' => 29.0,
            'test' => ['from_ms' => 1767225600000, 'to_ms' => 1765600000000 + 86400000, 'sealed_from_ms' => 1760000000000,
                'data' => 'CoinDCX 1-minute, recorded since Jan 2026', 'random_runs' => 1000, 'random_beaten_pct' => 29.0,
                'sealed' => ['trades' => 12, 'net_r' => -3.1, 'win_pct' => 33.3],
                'second_market' => ['market' => 'xau', 'market_name' => 'Gold', 'trades' => 58, 'net_r' => -4.4],
                'by_session' => [['label' => 'London', 'trades' => 30, 'net_r' => -6.0, 'win_pct' => 30.0], ['session' => 'New York', 'trades' => 31, 'net_r' => -3.5]],
                'by_month' => [['month' => 'Jan 2026', 'trades' => 5, 'net_r' => 1.2]], 'request' => ['id' => 7]],
        ]);
        $queued = array_replace($gold, ['v' => 9, 'id' => 'london-orb', 'name' => 'London open range', 'status' => 'testing', 'on_paper' => false,
            'market' => ['key' => 'crude', 'name' => 'Crude oil', 'venue' => 'coindcx'], 'cover' => null, 'gallery' => [],
            'backtest' => null, 'verdict' => null, 'random_beaten_pct' => null, 'what_if' => null, 'why' => null, 'risk' => null,
            'backtest_trades' => [], 'still_fails_if' => null, 'try_it' => null, 'paper' => ['stats' => ['trades' => 0], 'trades' => []]]);
        File::put($this->labDir.'/strategy/ema-pullback__silver.json', json_encode($tested));
        File::put($this->labDir.'/strategy/london-orb__crude.json', json_encode($queued));
        $index = json_decode(File::get($this->labDir.'/index.json'), true);
        foreach ([$tested, $queued] as $d) {
            $index['strategies'][] = ['id' => $d['id'], 'market' => $d['market']['key'], 'name' => $d['name'], 'status' => $d['status'], 'on_paper' => false,
                'timeframe' => $d['timeframe'], 'backtest' => $d['backtest'], 'paper' => ['trades' => 0], 'tag' => $d['tag'], 'verdict' => $d['verdict'], 'random_beaten_pct' => $d['random_beaten_pct']];
        }
        File::put($this->labDir.'/index.json', json_encode($index));
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_a_tested_only_strategy_shows_its_test_and_no_paper_record(): void
    {
        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(StrategyPage::class, ['market' => 'silver', 'id' => 'ema-pullback'])
            ->assertSee('Guess first')->assertDontSee('How we tested it')->assertDontSee('-3.1 R')
            ->call('guess', false)
            ->assertSee('❌ Did not hold up')->assertSee('How we tested it')->assertSee('-3.1 R')->assertSee('sealed months')
            ->assertSee('Tested because a visitor asked (request #7)')->assertSee('Second market')->assertSee('London')->assertDontSee('Paper record')->assertDontSee('paper trades closed');
        Livewire::withCookie(Visitor::COOKIE, $me)->test(LabHome::class)->assertSee('EMA pullback 15M')->assertSee('Not on paper');
    }

    public function test_a_strategy_in_the_test_queue_shows_its_rules_and_no_result(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'crude', 'id' => 'london-orb'])
            ->assertSee('In the test queue')->assertSee('Rules we will test')
            ->assertDontSee('Guess first')->assertDontSee('Backtest trades')->assertDontSee('Would you take it?');
        Livewire::test(LabHome::class)->assertSee('London open range')->assertSee('In the test queue');
        $this->get('/lab/crude/london-orb')->assertOk();
    }
}
