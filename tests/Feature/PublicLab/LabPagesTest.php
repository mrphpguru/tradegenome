<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Models\LabPrediction;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\Admin\LabWeekly;
use App\Livewire\PublicLab\LabHome;
use App\Livewire\PublicLab\StrategyPage;
use App\Livewire\PublicLab\TradeStory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabPagesTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_home_lists_every_strategy_with_its_delay_tag_without_sign_in(): void
    {
        $this->get('/lab')->assertOk()
            ->assertSee('Asia sweep FVG 5M')->assertSee('Opening range break')->assertSee('Guess first')->assertDontSee('+22.0 R')
            ->assertSee('Paper trade · shown 1 day late')
            ->assertSee('https://www.sebi.gov.in/legal/circulars/may-2026/norms-for-sharing-and-usage-of-price-data-for-educational-purposes_101293.html', false)
            ->assertSee('Not investment advice');
    }

    public function test_home_shows_a_result_once_the_visitor_guessed_it(): void
    {
        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', false);
        Livewire::withCookie(Visitor::COOKIE, $me)->test(LabHome::class)->assertSee('+22.0 R')->assertDontSee('-9.5 R');
    }

    public function test_home_filters_by_market(): void
    {
        Livewire::test(LabHome::class)->set('market', 'nifty')
            ->assertSee('Opening range break')->assertDontSee('Asia sweep FVG 5M');
    }

    public function test_the_result_stays_hidden_until_the_visitor_guesses(): void
    {
        $this->get('/lab/gold/asiafvg')->assertOk()->assertSee('Guess first to see the result')->assertDontSee('+22.0 R');

        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->set('winBand', '30-45')->call('guess', true)
            ->assertSee('Held up only on gold')->assertSee('99.7 %')->assertSee('Silver -6.2 R')
            ->assertSee('Backtest equity in R')->assertSee('Still fails if')->assertSee('t=125s', false)
            ->assertSee('100 % of 1 said it holds up');
        $this->assertDatabaseHas('lab_predictions', ['strategy_key' => 'asiafvg__gold', 'holds_up' => true, 'win_band' => '30-45']);
    }

    public function test_unknown_strategy_is_not_found(): void
    {
        $this->get('/lab/gold/nope')->assertNotFound();
        $this->get('/lab/gold/..%2F..%2Fenv')->assertNotFound();
    }

    public function test_an_indian_market_page_links_the_sebi_circular_and_shows_no_newer_data_than_published(): void
    {
        $this->get('/lab/nifty/orb')->assertOk()
            ->assertSee('NSE data · shown 30+ days late', false)
            ->assertSee('sebi.gov.in/legal/circulars/may-2026', false)
            ->assertSee('Not enough data yet (n = 0)', false);
    }

    public function test_replay_json_only_for_a_listed_trade(): void
    {
        $this->getJson('/lab/replay/gold/asiafvg/1764900000000')->assertOk()->assertJsonPath('kind', 'replay');
        $this->getJson('/lab/replay/gold/asiafvg/1764990000000')->assertNotFound();
    }

    public function test_challenge_answer_counts_once_per_visitor_and_returns_the_crowd(): void
    {
        $c = Livewire::withCookie(Visitor::COOKIE, (string) Str::uuid())->test(TradeStory::class, ['market' => 'gold', 'id' => 'asiafvg', 'entryMs' => 1764900000000]);
        $first = $c->call('answer', 'take', 1.5)->effects['returns'][0];
        $this->assertSame([1, 100], [$first['total'], (int) $first['take_pct']]);
        $this->assertSame(1.5, $first['stop']);
        $this->assertTrue($first['right']);
        $this->assertSame(['calls' => 1, 'right' => 1, 'taken' => 1], array_intersect_key($first['score'], array_flip(['calls', 'right', 'taken'])));
        $again = $c->call('answer', 'skip')->effects['returns'][0];
        $this->assertSame([1, 100], [$again['total'], (int) $again['take_pct']]);
        $this->assertFalse($first['again']);
        $this->assertTrue($again['again']);
        $this->assertSame(1, $again['score']['calls']);
        $this->get('/lab/gold/asiafvg/trade/1764900000000?challenge=1')->assertOk()->assertSee('Play this trade again')->assertSee('Another trade');
        $this->assertEquals(['total' => 0, 'take_pct' => null], $c->call('answer', 'maybe')->effects['returns'][0]);
    }

    public function test_backtest_trades_are_listed_after_the_guess_each_with_its_story_link(): void
    {
        $page = '/lab/gold/asiafvg';
        // the challenge button may link any published trade (random): the backtest table itself comes only after the guess
        $this->get($page)->assertOk()->assertSee('Backtest trades (2)')->assertDontSee('lab-trades', false)->assertDontSee('+2.40 R');
        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true);
        $this->withCookie(Visitor::COOKIE, $id)->get($page)->assertOk()
            ->assertSee('/lab/gold/asiafvg/trade/1760000000000')->assertSee('+2.40 R')->assertSee('-1.05 R')
            ->assertDontSee('/lab/gold/asiafvg/trade/1760100000000');
    }

    public function test_trade_page_serves_only_a_published_replay_and_loads_sentinels_story_view(): void
    {
        $this->get('/lab/gold/asiafvg/trade/1760000000000')->assertOk()->assertSee('data-lab-trade', false)
            ->assertSee('/lab/replay/gold/asiafvg/1760000000000')->assertSee('Backtest ·')->assertSee('lab-story', false);
        $this->get('/lab/gold/asiafvg/trade/1764900000000?challenge=1')->assertOk()->assertSee('Would you take it?')->assertSee('data-mode="ask"', false);
        $this->get('/lab/gold/asiafvg/trade/1760100000000')->assertNotFound();
        $this->getJson('/lab/replay/gold/asiafvg/1760000000000')->assertOk()->assertJsonPath('tf_ms', 300000);
        $this->getJson('/lab/replay/gold/asiafvg/1760100000000')->assertNotFound();
    }

    public function test_trade_page_carries_the_trade_card_with_its_rank_in_the_test(): void
    {
        $res = $this->get('/lab/gold/asiafvg/trade/1760000000000')->assertOk()
            ->assertSee('id="tradecard"', false)->assertSee('id="lab-details"', false)->assertSee('data-card=', false);
        preg_match("/data-card='([^']*)'/", $res->getContent(), $m);
        $card = json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true);
        $this->assertSame(['n' => 1, 'of' => 2], $card['rank']);
        $this->assertSame('4100', $card['trade']['entry']);
        $this->assertSame(1760003600000, $card['trade']['exit_ms']);
        $this->assertSame(2400, $card['trade']['what_if_1']['change']);
        $this->assertStringEndsWith('/lab/gold/asiafvg/trade/1764900000000', $card['next']);
    }

    public function test_rule_sheet_shows_every_part_in_full_and_old_flat_lists_still_read(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->assertSee('lab-rulesheet', false)->assertSeeInOrder(['Setup', 'Entry', 'Stop loss', 'Target', 'Exit', 'Risk per trade', 'Fees and slippage'])
            ->assertSee('Stop 1 point beyond the sweep wick.')->assertSee('Entry, stop, target, exit and risk in full');
        Livewire::test(StrategyPage::class, ['market' => 'nifty', 'id' => 'orb'])
            ->assertDontSee('lab-rulesheet', false)->assertSee('Buy a close above the high.');
    }

    public function test_verdict_badge_and_one_lakh_what_if_after_the_guess(): void
    {
        $this->assertSame('✅ Held up in our test', LabStrategyPage::badge(['code' => 'held_up', 'words' => 'x'])['text']);
        $this->assertSame('❌ Did not hold up', LabStrategyPage::badge(['code' => 'did_not_hold_up', 'words' => 'x'])['text']);
        $this->assertSame('👀 Watching on paper', LabStrategyPage::badge(['code' => 'watching', 'words' => 'x'])['text']);
        $this->assertSame('₹1,00,000', LabStrategyPage::rupees(100000));
        $this->assertSame('−₹12,34,567', LabStrategyPage::rupees(-1234567, true));

        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertDontSee('₹1 lakh what-if');
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true)
            ->assertSee('🔸 Held up only in this market')->assertSee('Held up only on gold')->assertSee('₹1 lakh what-if')->assertSee('₹1,24,000')->assertSee('+₹24,000')->assertSee('Past test, not a forecast.');
    }

    public function test_where_the_result_came_from_shows_only_after_the_guess_with_sample_sizes(): void
    {
        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->assertDontSee('Why it held up')->assertDontSee('The 5 largest wins');
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true)
            ->assertSee('🔍 Why it held up')->assertSee('The 5 largest wins add up to +14.0 R')
            ->assertSee('Long and short')->assertSee('By session')->assertSee('Asian / Tokyo')->assertSee('few trades')->assertSee('+18.5');
    }

    public function test_risk_box_shows_after_the_guess_with_the_deepest_drop_and_losing_run(): void
    {
        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertDontSee('Risk box');
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true)
            ->assertSee('⚖️ Risk box')->assertSee('Deepest drop -9.3 R')->assertSee('7 losses in a row at worst')
            ->assertSee('4.5 pts')->assertSee('8.4 % of the stop')->assertSee('26 of 48 trades ended at the stop')
            ->assertSee('back to that high 9 trades later')->assertSee('roughly 9.3 % of the balance');
    }

    public function test_share_cards_the_result_card_for_all_and_the_crowd_card_when_the_visitor_beat_the_crowd(): void
    {
        foreach (['a', 'b', 'c'] as $v) {
            LabPrediction::create(['strategy_key' => 'asiafvg__gold', 'visitor' => $v, 'holds_up' => false]);
        }
        $this->get('/lab/cover/gold/asiafvg/crowd')->assertOk();
        $this->get('/lab/gold/asiafvg?card=crowd')->assertOk()->assertSee('I beat the crowd on', false)->assertSee('/lab/cover/gold/asiafvg/crowd', false);
        $this->get('/lab/gold/asiafvg')->assertOk()->assertSee('/lab/cover/gold/asiafvg/og', false)->assertDontSee('I beat the crowd on', false);

        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true)
            ->assertSee('You called it.')->assertSee('25 % of 4 visitors got it right.')->assertSee('card=crowd', false)->assertSee('Save picture');
        $other = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $other)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', false)
            ->assertSee('Not this time.')->assertDontSee('card=crowd', false)->assertSee('/lab/cover/gold/asiafvg/og', false);
    }

    public function test_still_fails_if_and_try_it_yourself_show_after_the_guess(): void
    {
        $id = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertDontSee('Try it yourself');
        Livewire::withCookie(Visitor::COOKIE, $id)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true)
            ->assertSee('🎛 Try it yourself')->assertSee('2× wider')->assertSee('stop=2|target=2R', false)
            ->assertSee('1 nearby version,')->assertSee('As written')->assertSee('Same entries; only the exit changed.');
    }

    public function test_rule_pictures_show_under_their_part_and_only_listed_files_are_served(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->assertSee('The rules in pictures')->assertSee('/lab/img/gold/asiafvg/1-light.webp')->assertSee('/lab/img/gold/asiafvg/1-dark.webp')
            ->assertSee('Entry: the first close below the box, 7 Oct 2026.')->assertSee('trade/1760000000000?at=1760000300000', false);
        $this->get('/lab/img/gold/asiafvg/1-light.webp')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get('/lab/img/gold/asiafvg/9-light.webp')->assertNotFound();
        $this->get('/lab/img/gold/asiafvg/..%2Fx.webp')->assertNotFound();
        $this->get('/lab/gold/asiafvg/trade/1760000000000?shot=1&at=1760000300000&theme=light')->assertOk()
            ->assertSee('data-shot="1"', false)->assertSee('data-at="1760000300000"', false);
    }

    public function test_the_rule_in_pictures_page_tells_the_rule_in_order_with_a_win_and_a_loss(): void
    {
        $this->get('/lab/gold/asiafvg/pictures')->assertOk()
            ->assertSeeInOrder(['Entry', 'Exit', 'Stop loss'])
            ->assertSee('Stop 1 point beyond the sweep wick, never moved further away.')
            ->assertSee('Limit order at the fair value gap after the sweep.')
            ->assertSee('Same rule: one win, one loss')->assertSee('4 of 4')
            ->assertSee('property="og:image"', false)->assertSee('/lab/cover/gold/asiafvg/og', false);
        $this->get('/lab/nifty/orb/pictures')->assertNotFound();
        $this->get('/lab/gold/asiafvg')->assertOk()->assertSee('See the rule in 3 pictures')->assertDontSee('lab-hero', false)->assertSee('/lab/gold/asiafvg/pictures', false)
            ->assertSee('property="og:title"', false);
    }

    public function test_covers_show_on_the_leaderboard_and_only_listed_covers_are_served(): void
    {
        $this->get('/lab')->assertOk()->assertSee('/lab/cover/gold/asiafvg/thumb', false)->assertSee('lab-thumb locked', false)->assertDontSee('/lab/cover/nifty/orb', false);
        $this->get('/lab/cover/gold/asiafvg/og')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/lab/cover/gold/asiafvg/thumb')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get('/lab/cover/nifty/orb/og')->assertNotFound();
        $this->get('/lab/cover/gold/asiafvg/big')->assertNotFound();
        $this->get('/lab/weekly/2026-W50.jpg')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/lab/weekly/2026-W49.jpg')->assertNotFound();
    }

    public function test_the_owner_sees_the_weekly_post_to_copy_and_it_is_not_public(): void
    {
        Livewire::test(LabWeekly::class)->assertSee('2026-W50')->assertSee('4 tested, 1 held up after fees')->assertSee('/lab/weekly/2026-W50.jpg', false)
            ->assertSee('Asia sweep FVG 5M')->assertSee('Copy for WhatsApp')->assertSee('Copy for X')
            ->assertSee('utm_source=telegram', false)->assertSee('utm_campaign=weekly-2026-W50', false)->assertSee('utm_source=whatsapp', false)->assertSee('utm_source=x', false);
        $this->get('/admin/system/lab-weekly')->assertRedirect();
    }

    public function test_visitor_writes_are_limited_per_visitor_but_reading_is_not(): void
    {
        $c = Livewire::withCookie(Visitor::COOKIE, (string) Str::uuid())->test(TradeStory::class, ['market' => 'gold', 'id' => 'asiafvg', 'entryMs' => 1764900000000]);
        for ($i = 0; $i < TradeStory::WRITES_PER_VISITOR; $i++) {
            $this->assertSame(1, $c->call('answer', 'take')->effects['returns'][0]['total']);
        }
        $this->assertSame(0, $c->call('answer', 'take')->effects['returns'][0]['total']);
        for ($i = 0; $i < 70; $i++) {
            $this->get('/lab/gold/asiafvg')->assertOk();
        }
    }

    public function test_a_rule_flag_is_public_as_under_review_and_links_are_refused(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->set('flagStep', '2')->set('flagSays', 'The video says the sweep must close back inside the box.')->set('flagTime', '4:12')
            ->call('flag')->assertHasNoErrors()->assertSee('Entry · Under review')->assertSee('1 correction under review');

        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->set('flagStep', '2')->set('flagSays', 'join my group t.me/profits for the real rules')
            ->call('flag')->assertHasErrors('flagSays');
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->set('flagStep', '9')->set('flagSays', 'a step that does not exist')
            ->call('flag')->assertHasErrors('flagStep');
        $this->assertDatabaseCount('lab_rule_flags', 1);
    }

    public function test_request_queue_dedupes_links_and_votes(): void
    {
        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(LabHome::class)->set('requestUrl', 'https://www.youtube.com/watch?v=XYZ&utm_source=share')->call('requestTest')
            ->assertSee('Added to the queue');
        Livewire::withCookie(Visitor::COOKIE, $me)->test(LabHome::class)->set('requestUrl', 'https://youtube.com/watch?v=XYZ')->call('requestTest')
            ->assertSee('Already in the queue')->assertSee('✓ Voted');
        $this->assertDatabaseHas('lab_test_requests', ['url' => 'https://youtube.com/watch?v=XYZ', 'votes' => 1]);

        Livewire::withCookie(Visitor::COOKIE, (string) Str::uuid())->test(LabHome::class)->call('vote', 1)->assertSee('2 votes');

        Livewire::test(LabHome::class)->set('requestUrl', 'not a link')->call('requestTest')->assertHasErrors('requestUrl');
    }
}
