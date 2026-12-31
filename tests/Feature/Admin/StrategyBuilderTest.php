<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Actions\ImportRuleDraft;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\RulePieceRequest;
use App\Domain\PublicLab\Services\BuilderJobs;
use App\Livewire\Admin\BuilderChart;
use App\Livewire\Admin\BuilderPayoff;
use App\Livewire\Admin\BuilderVerdict;
use App\Livewire\Admin\BuilderVideo;
use App\Domain\StrategyCompiler\Blocks\IrDoctor;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\MarkCatalog;
use App\Domain\StrategyCompiler\Blocks\Vocabulary;
use App\Livewire\Admin\StrategyBuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

class StrategyBuilderTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/tg-builder-'.uniqid();  // approving exports the rule and paper writes records: never into the tracked storage folder
        \Illuminate\Support\Facades\File::ensureDirectoryExists($this->tmp.'/storage');
        $this->app->useStoragePath($this->tmp.'/storage');
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_only_the_owner_can_open_the_builder(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/system/strategy-builder')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_super_admin' => true]))->get('/admin/system/strategy-builder')
            ->assertOk()->assertSee('Build a strategy');
    }

    public function test_mcx_picks_a_commodity_and_any_contract_size_priced_from_the_main_contract(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'mcx')->call('chooseAsset', 'mcx_gold')->call('chooseTrade', 'options')
            ->assertSet('pickSize', 'GOLD')->assertSee('Gold mini')->assertDontSee('Gold petal')  // options: listed sizes only
            ->call('chooseTrade', 'futures')->assertSee('Gold petal')->assertSee('1 g, price per 1 g')
            ->call('chooseSize', 'GOLDPETAL')->call('chooseTf', '15m')->call('startBuilding')
            ->assertSet('stage', 'start')->assertSet('ir.market', 'mcx_gold')->assertSet('ir.tz', 'Asia/Kolkata')
            ->assertSet('ir.position.size', 'GOLDPETAL')->assertSet('ir.position.legs.0.kind', 'signal_future')
            ->assertSet('ir.position.legs.0.expiry', ['rule' => 'month', 'n' => 0]);
        $this->assertSame('futures', StrategyBuilder::tradeOf($b->get('ir')));
        $this->assertSame([], \App\Domain\StrategyCompiler\Blocks\OptionCatalog::errors($b->get('ir')['position'], 'mcx_gold'));
        $this->assertStringContainsString('Gold petal (1 g, price per 1 g a lot)', \App\Domain\StrategyCompiler\Blocks\OptionCatalog::words($b->get('ir')['position']));

        $c = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'mcx')->call('chooseAsset', 'mcx_crude')->call('chooseTrade', 'options')->call('chooseSize', 'CRUDEOILM')
            ->call('startBuilding')->assertSet('stage', 'trade')->assertSet('ir.position.size', 'CRUDEOILM')
            ->assertSee('Crude oil mini options')->assertSee('One lot = 10 barrels')
            ->call('useTemplate', 'short_straddle')->assertSet('ir.position.size', 'CRUDEOILM');  // NIFTY's weekly template: MCX lists monthly only
        $this->assertSame([['rule' => 'month', 'n' => 0], ['rule' => 'month', 'n' => 0]], array_column($c->get('ir')['position']['legs'], 'expiry'));
        $this->assertSame([], \App\Domain\StrategyCompiler\Blocks\OptionCatalog::errors($c->get('ir')['position'], 'mcx_crude'));
        $c->call('toRule')->call('startKind', 'time')->assertSet('ir.setup.0.window.from', '09:05')->assertSee('09:05, every chosen day');
    }

    public function test_the_live_gate_comes_from_one_config_for_every_market(): void
    {
        $this->assertSame(['30 trades on paper', 'the paper result is close to the backtest', 'grade A or B'],
            \App\Domain\Strategy\Support\LiveGate::lines());
        $this->assertDoesNotMatchRegularExpression('/<li>\d+ trades on paper/', (string) file_get_contents(resource_path('views/livewire/admin/partials/builder-review.blade.php')));
    }

    public function test_the_first_screen_picks_the_market_and_the_builder_shows_only_what_it_trades(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->assertSet('stage', 'market')->assertSee('Start building a strategy')->assertSee('NSE')->assertSee('MCX')->assertSee('Crypto')
            ->assertDontSee('Start building →')  // nothing else until a market is picked
            ->call('choosePack', 'mcx')->assertSet('pickAsset', 'mcx_gold')->assertSee('What you trade')->assertSee('Contract size')
            ->call('choosePack', 'nse')->assertSet('pickAsset', 'nifty')->assertSet('pickTrade', 'options')->assertSet('pickTf', '15m')
            ->assertSee('09:15 to 15:30 IST')->assertSee('Results stay private')
            ->call('chooseAsset', 'banknifty')->call('startBuilding')->assertSet('stage', 'market')  // planned: not yet
            ->call('chooseAsset', 'nifty')->call('chooseTf', '5m')->call('startBuilding')
            ->assertSet('stage', 'trade')->assertSee('Step 2 of 5 · What you trade')->assertSee('Open the option chain')->assertSee('Future, this month')
            ->assertSee('Buy one option')->assertDontSee('Collar (future, put and call)')
            ->call('flipLeg', 0)->assertSet('ir.position.legs.0.side', 'sell')->call('legLots', 0, 2)->assertSet('ir.position.legs.0.lots', 3)
            ->call('legExpiry', 0, 'month:1')->assertSet('ir.position.legs.0.expiry', ['rule' => 'month', 'n' => 1])
            ->call('addLegs', [['side' => 'sell', 'kind' => 'CE', 'n' => 4, 'expiry' => 'week', 'en' => 0], ['side' => 'buy', 'kind' => 'CE', 'n' => 8, 'expiry' => 'week', 'en' => 0]])
            ->assertCount('ir.position.legs', 3)->assertSet('ir.position.legs.2.strike', ['rule' => 'atm', 'n' => 8])
            ->call('removeLeg', 2)->call('removeLeg', 1)
            ->call('toRule')->assertSet('stage', 'start')->call('toExits')->assertSet('stage', 'exit')->call('toCheck')
            ->assertSet('stage', 'build')->assertSet('ir.market', 'nifty')->assertSet('ir.tf', '5m')->assertSet('ir.tz', 'Asia/Kolkata')
            ->assertSet('ir.name', 'NIFTY 50 options 5M')->assertSet('ir.position.instrument', 'options')
            ->assertSee('NSE · NIFTY 50')->assertSee('Change market')
            ->call('addStep', 'candle')
            ->call('changeMarket')->call('chooseTrade', 'hybrid')->call('startBuilding')
            ->assertSet('stage', 'trade')->assertSet('ir.position.template', 'future_protective_put')->assertSee('Collar (future, put and call)')->assertSee('+ Buy future')->assertDontSee('Iron condor')
            ->call('addLeg', 'sell', 'FUT')->assertSet('ir.position.legs.2.expiry', ['rule' => 'month', 'n' => 0])
            ->call('toRule')->call('toExits')->assertSee('Step 4 of 5')->call('toCheck')->assertSee('Hybrid (future + options)')
            ->call('changeMarket')->assertSet('pickTrade', 'hybrid')->call('chooseTrade', 'options')->call('startBuilding')->assertSet('ir.position.template', 'buy_one')
            ->call('changeMarket')->assertSet('stage', 'market')->assertSet('pickPack', 'nse')->assertSet('pickTrade', 'options')
            ->call('choosePack', 'crypto')->assertSet('pickAsset', 'xau')->assertSet('pickTrade', 'perpetual')->set('pickName', 'Gold candles')
            ->call('startBuilding')
            ->assertSet('ir.market', 'xau')->assertSet('ir.tz', 'Europe/London')->assertSet('ir.name', 'Gold candles')
            ->assertSet('ir.setup.0.block', 'candle');  // the steps stay; the legs start again
        $this->assertArrayNotHasKey('position', $b->get('ir'));
    }

    public function test_when_the_trade_starts_is_one_sentence_screen_with_a_story_and_its_json(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('startBuilding')->call('toRule')->assertSet('stage', 'start')
            ->assertSee('When should the trade start?')->assertSee('Step 3 of 5')->assertSee('Which way?')
            ->assertSee('Coming soon: India VIX')->assertSee('Between two times')->assertSee('Expiry day');
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('startBuilding')->call('toRule')
            ->call('startKind', 'time')->assertSet('ir.setup.0.window.from', '09:20')->assertSee('Start</b> at 09:20 IST', false)
            ->call('setDays', 'tue')->assertSet('ir.days', ['tue'])->call('setDays', 'weekdays')
            ->call('startKind', 'rsi')->assertSet('ir.setup.0.block', 'rsi')->assertSet('ir.setup.0.params.condition', 'cross_with_direction')->assertSet('ir.direction_from', 's')
            ->call('startKind', 'time')->assertSee('or let Buy if / Sell if below decide')
            ->call('addWay', 'long')->assertSet('ir.side', 'both')->call('addLine', 0, 'rsi_level')->set('ir.ways.0.all.0.params.level', '52')
            ->call('addLine', 0, 'price_vs_ema')->call('addLine', 0, 'nope')
            ->call('addWay', 'short')->call('addLine', 1, 'rsi_level')->set('ir.ways.1.all.0.params.side', 'below')->set('ir.ways.1.all.0.params.level', '32')
            ->call('addWay', 'long')->call('addLine', 2, 'price_vs_level')->call('addLine', 2, 'expiry_day')
            ->assertCount('ir.ways', 3)->assertCount('ir.ways.0.all', 2)->assertSee('▲ Buy if · way 2')->assertSee('— or —')
            ->assertSee('Buy if</b> the last closed 1H RSI(14) is above 52 and the last closed 15M candle is above EMA(20), or if', false)
            ->assertSee('Neither? No trade at that start.')
            ->call('toggleGuard', 'max_losses')->call('toggleGuard', 'wait_after_stop_min')->call('toggleGuard', 'skip_expiry')
            ->assertSet('ir.day_limits', ['max_losses' => 2, 'wait_after_stop_min' => 15, 'skip_expiry' => 'week'])
            ->assertSee('no new start within 15 minutes of a stop-out')
            ->assertSee('"side": "short"');
        $this->assertSame([], app(IrValidator::class)->validate(array_replace($b->get('ir'), [
            'entry' => ['block' => 'order', 'params' => ['type' => 'close']], 'stop' => ['block' => 'stop', 'params' => ['at' => 'none']],
            'target' => ['block' => 'target', 'params' => ['kind' => 'none']], 'exit' => [['block' => 'time_exit', 'params' => ['at' => '15:15']]]])));
        $this->assertContains('Sell if', array_column(app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class)->sheet($b->get('ir'))['rules'], 'title'));
        $b->call('addWay', 'short');
        $this->assertContains('ways[3].all: needs 1–6 lines: add a line or remove the box', app(IrValidator::class)->validate($b->get('ir')));
        $b->call('removeWay', 3)->call('removeLine', 0, 1)->assertCount('ir.ways.0.all', 1)->call('removeWay', 2)->call('removeWay', 1)->call('removeWay', 0)
            ->call('toggleGuard', 'skip_expiry')
            ->call('toExits')->assertSet('stage', 'exit')->call('toCheck')->assertSet('stage', 'build')->assertSee('Change the start')->call('toStart')->assertSet('stage', 'start');
        $this->assertArrayNotHasKey('ways', $b->get('ir'));

        // owner 27 Dec 2026: "Mcx does not have weekly expiry"
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'mcx')->call('chooseAsset', 'mcx_natgas')->call('chooseTrade', 'options')
            ->call('chooseSize', 'NATGASMINI')->call('startBuilding')->call('toRule')->assertSeeInOrder(['It is the', 'monthly', 'expiry day'])
            ->call('toggleGuard', 'skip_expiry')->call('addWay', 'long')->call('addLine', 0, 'expiry_day')->assertDontSee('weekly')
            ->assertSet('ir.day_limits.skip_expiry', 'month')->assertSet('ir.ways.0.all.0.params.expiry', 'month')
            ->set('ir.day_limits.skip_expiry', 'week')->assertSet('ir.day_limits.skip_expiry', 'month');
        $this->assertSame(['week', 'month'], \App\Domain\StrategyCompiler\Blocks\OptionCatalog::expiryDays('nifty'));
        $this->assertSame(['month'], \App\Domain\StrategyCompiler\Blocks\OptionCatalog::expiryDays('mcx_crude'));

        $gold = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->assertSet('stage', 'start')->assertSee('Step 2 of 6')->assertDontSee('It is the')->call('toggleGuard', 'skip_expiry')
            ->call('addWay', 'long')->call('addLine', 0, 'expiry_day');
        $this->assertArrayNotHasKey('day_limits', $gold->get('ir'));
        $this->assertContains('ways[0].all[0].block: this market has no options, so it has no expiry day', app(IrValidator::class)->validate($gold->get('ir')));
    }

    public function test_the_library_starts_macd_cross_supertrend_flip_and_bollinger_close(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'macd_cross')->assertSet('ir.setup.0.block', 'macd_cross')->assertSet('ir.setup.0.params.tf', '1h')->assertSet('ir.direction_from', 's')
            ->assertSee('Start the trade</b> when on 1-hour candles the MACD line (12, 26, 9) crosses its signal line: up to buy, down to sell.', false)
            ->assertSee('up through the signal line = buy, down through it = sell')
            ->call('startKind', 'supertrend_flip')->assertSee('on 15-minute candles Supertrend (10, 3) flips: up to buy, down to sell', false)
            ->call('startKind', 'bands_break')->assertSee('a 15-minute candle closes outside the Bollinger bands (20, 2): up to buy, down to sell', false)
            ->set('ir.setup.0.params.fade', true)->assertSee('up to sell, down to buy (against the move)', false);
        $this->assertSame('indicator', StrategyBuilder::startOf($b->get('ir')));
        $this->assertSame([], app(IrValidator::class)->validate(array_replace($b->get('ir'), [
            'entry' => ['block' => 'order', 'params' => ['type' => 'close']], 'stop' => ['block' => 'stop', 'params' => ['at' => 'points', 'points' => 5]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]]])));
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'nse')->call('startBuilding')->call('toRule')
            ->call('startKind', 'supertrend_flip')->assertSet('ir.setup.0.block', 'supertrend_flip')->assertSee('Supertrend flips');
    }

    public function test_price_action_starts_with_a_trend_line_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'price')->assertSet('ir.setup.0.block', 'trend_line')->assertSet('ir.setup.0.params.swing', 5)->assertSet('ir.direction_from', 's')
            ->assertSee('a 15-minute candle closes across a trend line: above a falling line to buy, below a rising line to sell (joining wicks, with 2 or more touches)')
            ->set('ir.setup.0.params.what', 'retest')->assertSee('comes back to it and a 15-minute candle closes away again')
            ->set('ir.setup.0.params.what', 'bounce')->assertSee('Buy: held')
            ->call('addOnlyIf', 'trend_line_side')
            ->call('toWay')->call('setWay', 'signal')->assertSee('Buy or sell as the trend line says')->call('toExits')
            ->set('ir.stop.params.at', 'line')->assertSee('points beyond it, at least')
            ->assertSet('ir.stop.params.min_atr', 1)->assertSee('the trend line, at least 1 ATR from entry');
        $b->set('ir.stop.params.at', 'atr');
        $this->assertArrayNotHasKey('min_atr', $b->get('ir.stop.params'));
        $b->set('ir.stop.params.at', 'line')->set('ir.stop.params.min_atr', '')->assertSee('no smallest distance set');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $this->assertContains('line', StrategyBuilder::stopChoices($b->get('ir')));
        $b->call('toStart')->call('startKind', 'ema')->assertSet('ir.stop.params.at', 'atr');  // no trend line left: never a stop without a price
        $this->assertSame(['signal_candle', 'points', 'atr', 'level'], StrategyBuilder::stopChoices($b->get('ir')));

        Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'nse')->call('startBuilding')->call('toRule')
            ->call('startKind', 'price')->assertSet('ir.setup.0.block', 'trend_line')->assertSee('closes across a trend line');
    }

    public function test_price_action_can_start_at_a_level_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'level')->assertSet('ir.setup.0.block', 'level')->assertSet('ir.direction_from', 's')
            ->assertSet('ir.setup.0.params.items', ['lvl:prev_day'])->assertSee('Which levels count?')->assertSee('✓ Previous day')
            ->assertSee("a 15-minute candle closes above a level, to buy; or closes below a level, to sell. Levels: the previous trading day's high and low")
            ->call('toggleChoice', 'ir.setup.0.params.items', 'session:asia')->call('toggleChoice', 'ir.setup.0.params.items', 'round:50')
            ->assertSee("Levels: the previous trading day's high and low, today's Asian / Tokyo high and low and round numbers (every 50)")
            ->set('ir.setup.0.params.what', 'retest')->assertSee('Buy: came back, held')
            ->set('ir.setup.0.params.what', 'sweep')->assertSee('Sell: closed back below')->assertSee('a false break')
            ->set('ir.setup.0.params.what', 'bounce')->assertSee('Sell: turned away')
            ->call('toWay')->call('setWay', 'signal')->call('toExits')
            ->set('ir.stop.params.at', 'line')->assertSet('ir.stop.params.min_atr', 1)->assertSee('the level, at least 1 ATR from entry')
            ->assertDontSee('the trend line, at least');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $b->call('toStart');
        foreach ($b->get('ir.setup.0.params.items') as $it) {
            $b->call('toggleChoice', 'ir.setup.0.params.items', $it);
        }
        $b->assertSee('Tap at least one level');
        $this->assertNotSame([], app(IrValidator::class)->validate($b->get('ir')));

        foreach (['nse', 'mcx'] as $pack) {
            $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->call('startBuilding')->call('toRule')
                ->call('startKind', 'level')->assertSee('Which levels count?')->assertSee('Previous day');
            $this->assertStringNotContainsString('trading day', implode(' ', MarkCatalog::levelGroups($b->get('ir.market'))[1]['main']));  // it ends with the day
            foreach (MarkCatalog::levelGroups($b->get('ir.market')) as $g) {
                foreach (array_keys($g['main'] + $g['more']) as $it) {
                    $this->assertTrue(MarkCatalog::valid($it, $b->get('ir.market')), $it);
                }
            }
        }
    }

    public function test_price_action_can_start_from_market_structure_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'structure')->assertSet('ir.setup.0.block', 'structure')->assertSet('ir.setup.0.params.swing', 5)->assertSet('ir.direction_from', 's')
            ->assertSee('in an up trend a 15-minute candle closes above the last high, to buy; or in a down trend it closes below the last low, to sell')
            ->assertSee('Buy: closed above the last high')
            ->set('ir.setup.0.params.what', 'continue_back')->assertSee('Buy: came back, held')
            ->set('ir.setup.0.params.what', 'turn')->assertSee('Sell: closed below the last low')->assertSee('closes above the last high, to buy.')
            ->set('ir.setup.0.params.what', 'turn_back')->assertSee('Sell: came back, turned away')
            ->set('ir.setup.0.params.swing', 3)->assertSee('(swings of 3 candles)')
            ->call('addOnlyIf', 'structure_side')
            ->call('toWay')->call('setWay', 'signal')->assertSee('Buy or sell as the market structure says')->call('toExits')
            ->set('ir.stop.params.at', 'line')->assertSet('ir.stop.params.min_atr', 1)->assertSee('the broken high or low, at least 1 ATR from entry');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $b->call('toStart')->call('startKind', 'ema')->assertSet('ir.stop.params.at', 'atr');

        foreach (['nse', 'mcx'] as $pack) {
            Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->call('startBuilding')->call('toRule')
                ->call('startKind', 'structure')->assertSee('When the market')->assertSee('closes above the last high, to buy');
        }
    }

    public function test_price_action_can_start_from_a_candle_shape_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'candle_shape')->assertSet('ir.setup.0.params.what', 'engulfing')->assertSet('ir.setup.0.params.where', 'anywhere')->assertSet('ir.direction_from', 's')
            ->assertSee('a 15-minute engulfing candle closes: green to buy, red to sell.')->assertSee('Buy: green covers red')->assertDontSee('Which levels count?')
            ->set('ir.setup.0.params.what', 'rejection')->assertSee('Buy: long tail down')
            ->set('ir.setup.0.params.where', 'swing')->assertSee('closes at the last high or low (buy at the low, sell at the high): tail down to buy, tail up to sell')
            ->set('ir.setup.0.params.min_atr', 0.5)->assertSee('(at least 0.5 ATR tall)')
            ->set('ir.setup.0.params.what', 'inside_break')->assertSee('Buy: closed past the big candle')
            ->set('ir.setup.0.params.what', 'strong')->assertSee('Buy: strong green candle')
            ->set('ir.setup.0.params.where', 'level')->assertSee('Which levels count?')->assertSee('Tap at least one level');
        $b->set('ir.setup.0.params.swing', '')->call('addOnlyIf', 'structure_side')->set('ir.ways.0.all.0.params.swing', 99);
        $said = array_column(app(IrDoctor::class)->diagnose($b->get('ir'), app(IrValidator::class)->validate($b->get('ir'))), 'text');
        $this->assertContains('Step 1 (Candle shape): tap at least one level.', $said);  // plain words, never a setting's raw name
        $this->assertContains('Step 1 (Candle shape): type how many candles on each side make a swing, 2 to 20.', $said);
        $this->assertContains('A check (Market structure (trend)): type how many candles on each side make a swing, 2 to 20.', $said);
        $b->set('ir.setup.0.params.swing', 5)->set('ir.ways.0.all.0.params.swing', 5);
        $b->call('toggleChoice', 'ir.setup.0.params.items', 'lvl:prev_day')->assertSee('at one of your levels (buy at a low, sell at a high)')
            ->call('addOnlyIf', 'candle_side')
            ->call('toWay')->call('setWay', 'signal')->assertSee('Buy or sell as the candle shape says')->call('toExits')
            ->set('ir.stop.params.at', 'swing')->assertSet('ir.stop.params.min_atr', 1)->assertSee('the far end of the candle shape, at least 1 ATR from entry');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $b->call('toStart')->set('ir.setup.0.params.where', 'anywhere')->call('toExits');
        $this->assertArrayNotHasKey('items', $b->get('ir.setup.0.params'));

        foreach (['nse', 'mcx'] as $pack) {
            Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->call('startBuilding')->call('toRule')
                ->call('startKind', 'candle_shape')->assertSee('engulfing candle closes: green to buy, red to sell');
        }
    }

    public function test_price_action_can_start_from_a_zone_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'zone')->assertSet('ir.setup.0.params.what', 'bounce')->assertSet('ir.setup.0.params.zone', 'sr_zone')->assertSet('ir.direction_from', 's')
            ->assertSee('price touches a support zone and a 15-minute candle closes back above, to buy; or touches a resistance zone and closes back below, to sell.')
            ->assertSee('Buy: turned away')->assertSee('A zone needs at least')->assertDontSee('coming soon')
            ->set('ir.setup.0.params.touches', 4)->set('ir.setup.0.params.height_atr', 1)->assertSee('(4 or more touches, touches at most 1 ATR apart)')
            ->set('ir.setup.0.params.what', 'sweep')->assertSee('Sell: closed back below')
            ->set('ir.setup.0.params.what', 'break')->assertSee('closes above a resistance zone, to buy; or closes below a support zone, to sell')
            ->set('ir.setup.0.params.zone', 'equal_hl')->assertSee('closes above equal highs, to buy')->assertDontSee('A zone needs at least')->assertDontSee('4 or more touches')
            ->set('ir.setup.0.params.what', 'retest')->assertSee('Buy: came back, held')
            ->set('ir.setup.0.params.zone', 'channel')->assertSee('price closes past the lower line of a channel or the upper line of a channel, comes back to it')
            ->set('ir.setup.0.params.what', 'bounce')->assertSee('two parallel lines, one over the highs, one under the lows');
        $b->set('ir.setup.0.params.zone', 'order_block')->assertSee('price touches an order block under it and a 15-minute candle closes back above, to buy')
            ->assertSee('the last opposite candle before a strong move')->assertSee('A swing is the high or low of')->assertDontSee('The strong move must close at least')
            ->set('ir.setup.0.params.zone', 'supply_demand')->assertSee('price touches a demand zone and a 15-minute candle closes back above, to buy; or touches a supply zone')
            ->assertSee('The strong move must close at least')->assertDontSee('A swing is the high or low of')
            ->set('ir.setup.0.params.move_atr', 3)->assertSee('(the strong move closes at least 3 ATR away)');
        foreach (['bounce' => 'Buy: turned away', 'retest' => 'Buy: came back, held', 'sweep' => 'Buy: closed back above', 'break' => 'Buy: closed above'] as $way => $picture) {
            $b->set('ir.setup.0.params.what', $way)->assertSee($picture);
        }
        $b->set('ir.setup.0.params.zone', 'fib')->set('ir.setup.0.params.what', 'bounce')->assertSee('The pullback gives back')->assertSee('Buy: turned away')
            ->assertSee('price gives back 50 to 61.8% of the last move up and a 15-minute candle closes back above that zone, to buy')
            ->set('ir.setup.0.params.part', '62_79')->assertSee('gives back 61.8 to 78.6% of the last move down and closes back below it, to sell');
        $moves = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')->call('startKind', 'zone')
            ->set('ir.setup.0.params.zone', 'fib')->call('toWay')->call('setWay', 'signal')->call('toExits')->assertSee('127.2% of the last move')
            ->set('ir.target.params.kind', 'move_127');
        $this->assertSame([], app(IrValidator::class)->validate($moves->get('ir')));
        $moves->call('toCheck')->assertSee('127.2% of the last move');
        $moves->call('toStart')->set('ir.setup.0.params.what', 'break');  // now the trade goes against the move: said, never changed silently
        $said = array_column(app(IrDoctor::class)->diagnose($moves->get('ir'), app(IrValidator::class)->validate($moves->get('ir'))), 'text');
        $this->assertStringContainsString('Fibonacci pullback', implode(' ', $said));
        $moves->set('ir.target.params.kind', 'r')->call('toExits')->assertDontSee('127.2% of the last move');
        $b->set('ir.setup.0.params.swing', '');
        $said = array_column(app(IrDoctor::class)->diagnose($b->get('ir'), app(IrValidator::class)->validate($b->get('ir'))), 'text');
        $this->assertContains('Step 1 (Zone): type how many candles on each side make a swing, 2 to 20.', $said);
        $b->set('ir.setup.0.params.swing', 5)->call('addOnlyIf', 'zone_side')
            ->call('toWay')->call('setWay', 'signal')->assertSee('Buy or sell as the zone says')->call('toExits')
            ->set('ir.stop.params.at', 'line')->assertSet('ir.stop.params.min_atr', 1)->assertSee('the far edge of the zone, at least 1 ATR from entry');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));

        foreach (['nse', 'mcx'] as $pack) {
            Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->call('startBuilding')->call('toRule')
                ->call('startKind', 'zone')->assertSee('When price')->assertSee('touches a resistance zone and closes back below, to sell');
        }
    }

    public function test_round_numbers_follow_the_market_when_a_rule_is_copied(): void
    {
        $this->assertSame('round:50', MarkCatalog::onMarket('round:50', 'xau', 'xau'));
        $this->assertNotSame('round:50', MarkCatalog::onMarket('round:50', 'xau', 'ng'));
        $this->assertSame('lvl:prev_day', MarkCatalog::onMarket('lvl:prev_day', 'xau', 'ng'));
        $ir = ['setup' => [['block' => 'level', 'params' => ['items' => ['lvl:prev_day', 'round:50']]]]];
        $this->assertSame([['path' => 'setup.0.params.items', 'block' => 'level', 'param' => 'items', 'value' => 50.0]], app(Vocabulary::class)->pricePoints($ir));
    }

    public function test_the_bias_check_picks_its_timeframes_and_not_against(): void
    {
        // bias-tfs-1 (owner 29 Dec 2026): which timeframes decide, majority or all, with or not against
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'ema')->call('toWay')->call('setWay', 'own')
            ->call('addLine', 0, 'bias_side')
            ->assertSee('not against the trade')->assertSee('Daily only')->assertSee('the timeframes above my chart')->assertSee('all of them')
            ->set('ir.ways.0.all.0.params.mode', 'not_against')->set('ir.ways.0.all.0.params.frames', '4h_1d')
            ->assertSee("Sentinel&#039;s bias (4H and Daily, more than half agreeing) is not against", false);
        $errors = app(IrValidator::class)->validate($b->get('ir'));
        $this->assertSame([], array_values(array_filter($errors, fn ($e) => str_contains($e, 'ways[0]'))), implode(' | ', $errors));
    }

    public function test_a_level_start_takes_untouched_zones_and_a_session_window(): void
    {
        // owner 31 Dec 2026: "take any not tap poi or high low of previous new york", "OB FVG", "trade will start when asian session start"
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'level')->assertSee('Untouched zones (POI)')->assertSee('Only during');
        foreach (['lvl:prev:ny_0830_1530', 'poi:order_block', 'poi:fvg'] as $it) {
            $b->call('toggleChoice', 'ir.setup.0.params.items', $it);
        }
        $b->call('startWindow', 'asia')->assertSet('ir.setup.0.window', ['session' => 'asia']);
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $b->call('startWindow', '')->assertSet('ir.setup.0.window', ['from' => '00:00', 'to' => '23:59']);
        $this->assertFalse(MarkCatalog::valid('poi:supply', 'xau'));
        foreach (MarkCatalog::levelGroups('xau', true) as $g) {  // every pill is an item the rule can hold
            foreach (array_keys($g['main'] + $g['more']) as $it) {
                $this->assertTrue(MarkCatalog::valid($it, 'xau'), $it);
            }
        }
        $groups = MarkCatalog::levelGroups('xau', true);
        $this->assertSame(['poi:order_block', 'poi:fvg'], array_keys(end($groups)['main']));
        $this->assertArrayNotHasKey('poi:fvg', collect(MarkCatalog::levelGroups('xau'))->flatMap(fn ($g) => $g['main'] + $g['more'])->all());
    }

    public function test_the_room_check_ticks_sentinels_liquidity_levels(): void
    {
        // room-1 (owner 29 Dec 2026): "Room to the next level" with Sentinel's liquidity levels in its tick list
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'ema')->call('toWay')->call('setWay', 'own')
            ->assertSee('Room to the next level')
            ->call('addLine', 0, 'room_to_level')->assertSet('ir.ways.0.all.0.params.items', ['lvl:prev_day'])
            ->assertSee("Sentinel's liquidity levels")
            ->call('toggleChoice', 'ir.ways.0.all.0.params.items', 'liq:4h')
            ->assertSet('ir.ways.0.all.0.params.items', ['lvl:prev_day', 'liq:4h'])
            ->call('toggleChoice', 'ir.ways.0.all.0.params.items', 'lvl:prev_day')
            ->assertSet('ir.ways.0.all.0.params.items', ['liq:4h'])
            ->assertSee("the nearest of Sentinel's 4H swing highs and lows in the trade's way is at least the target's distance from the entry");
        $errors = app(IrValidator::class)->validate($b->get('ir'));
        $this->assertSame([], array_values(array_filter($errors, fn ($e) => str_contains($e, 'ways[0]'))), implode(" | ", $errors));
    }

    public function test_the_library_indicator_checks_are_in_the_picker_and_read_in_the_story(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('startKind', 'ema')->call('toWay')->call('setWay', 'own')
            ->assertSee('MACD')->assertSee('Supertrend')->assertSee('ADX (trend strength)')->assertSee('Bollinger bands')->assertSee('Price and an SMA')
            ->assertSee('Coming soon: Ichimoku')->assertDontSee('Coming soon: VWAP')->assertSee('Price and VWAP')->assertSee('Volume')->assertSee('the last closed 1H MACD(12, 26, 9) line is above its signal line')
            ->call('addLine', 0, 'macd_level', ['fast' => 8, 'slow' => 21, 'signal' => 5])->call('addLine', 0, 'adx_level')
            ->call('addLine', 1, 'supertrend_side')->set('ir.ways.1.all.0.params.side', 'below')->call('addLine', 1, 'bands_side')->call('addLine', 1, 'price_vs_sma')
            ->assertSet('ir.ways.0.all.0.params.fast', 8)
            ->assertSee('on 1-hour candles the MACD line (8, 21, 5) is above its signal line and on 1-hour candles ADX (14) is above 25', false)
            ->assertSee('Supertrend (10, 3) points down', false);
        $this->assertSame([], app(IrValidator::class)->validate(array_replace($b->get('ir'), [
            'entry' => ['block' => 'order', 'params' => ['type' => 'close']], 'stop' => ['block' => 'stop', 'params' => ['at' => 'points', 'points' => 5]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]]])));
        $b->call('addLine', 0, 'macd_level')->set('ir.ways.0.all.2.params.side', 'below');
        $this->assertSame([], app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($b->get('ir')));  // other numbers: another line
        $b->call('addLine', 1, 'supertrend_side');
        $this->assertCount(1, app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($b->get('ir')));  // up and down at once never trades
    }

    private function exitStep(string $template, string $pack = 'nse')
    {
        return Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))->test(StrategyBuilder::class)
            ->call('choosePack', $pack)->call('chooseTrade', 'options')->call('startBuilding')->call('useTemplate', $template)
            ->call('toRule')->call('startKind', 'time')->call('toExits')->assertSet('stage', 'exit');
    }

    /** Owner 26 Dec 2026 (mockup 126): "If any leg give lose by 50% book the lose and let the other leg continue". */
    public function test_each_leg_of_a_straddle_gets_its_own_rule_and_may_enter_again(): void
    {
        $b = $this->exitStep('short_straddle')->assertSee('Each leg on its own')->call('setLegMode', 'own')
            ->assertSet('ir.position.legs.0.exit', ['stop' => ['unit' => 'pct', 'value' => 50], 'then' => 'stay'])
            ->assertSee('Leg 1 · Sell call')->assertSee('Put stays')->assertSee('Example: sold at 100, closes at 150')
            ->assertSee('This can close every leg before leg 1 (sell call) reaches its 50% stop.')->assertSee('sold above ₹62.')  // ₹2,000 ÷ (65 × 50 %)
            ->call('toggleLeg', '1', 'again')->assertSet('ir.position.legs.0.exit.again', ['how' => 'first_price', 'times' => 1, 'until' => '14:00'])
            ->call('setLeg', '1', 'again.how', 'new_strike')->call('setLeg', '1', 'again.minutes', '10')
            ->call('setLeg', '2', 'stop.value', '30')->call('toggleLeg', '2', 'at')->assertSet('ir.position.legs.1.exit.at', '14:30')
            ->assertSee('Leg 1 (sell call): stop at 50% against it, then the others stay open; enter again after 10 minutes at a new strike by its own strike rule, at most 1 time a day, not after 14:00 IST.');
        $v = app(IrValidator::class);
        $this->assertSame([], $v->validate($b->get('ir')));
        $b->call('setLeg', '1', 'then', 'close')->assertSet('ir.position.legs.0.exit.again', null)  // nothing left to enter beside
            ->call('toggleExit', 'loss')->assertDontSee('This can close every leg before')
            ->call('setLeg', '1', 'stop.value', '')->call('setLeg', 'zz', 'then', 'stay')->call('setLeg', '9', 'then', 'stay');
        $this->assertNotSame([], $v->validate($b->get('ir')));  // an empty box is not a stop
        $b->call('setLegMode', 'off');
        $this->assertArrayNotHasKey('exit', $b->get('ir')['position']['legs'][0]);
    }

    public function test_from_three_legs_the_sold_and_the_bought_share_one_setting_each(): void
    {
        $b = $this->exitStep('iron_condor')->call('setLegMode', 'own')
            ->assertSet('ir.position.leg_rules', ['sold' => ['stop' => ['unit' => 'pct', 'value' => 50], 'then' => 'stay'], 'bought' => ['then' => 'stay']])
            ->assertSee('Sold legs · 2 of 2')->assertSee('Bought legs · 2 of 2')->assertDontSee('This leg protects a sold one')->assertDontSee('its own setting');
        $legs = $b->get('ir')['position']['legs'];
        $sold = (string) (array_search('sell', array_column($legs, 'side'), true) + 1);
        $bought = (string) (array_search('buy', array_column($legs, 'side'), true) + 1);
        $b->set('legOpen', $sold)->call('setLeg', $sold, 'stop.value', '30')->assertSee('Sold legs · 1 of 2')->assertSee('its own setting')
            ->call('toggleLeg', $bought, 'stop')->assertSee('This leg protects a sold one')
            ->call('resetLeg', $bought, true)->assertDontSee('This leg protects a sold one')
            ->call('resetLeg', $sold)->assertSee('Sold legs · 2 of 2');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
    }

    /** An old rule opens unchanged (its saved test stays valid); its first edit writes the new form. MCX works the same, in its own hours. */
    public function test_an_older_leg_stop_shows_as_same_for_all_and_mcx_uses_its_own_hours(): void
    {
        $b = $this->exitStep('short_straddle')->set('ir.position.leg_stop', ['pct' => 30, 'others_to_cost' => true])->call('toExits')
            ->assertSet('ir.position.leg_stop', ['pct' => 30, 'others_to_cost' => true])->assertSee('Every leg')
            ->call('setLeg', 'all', 'stop.value', '40')->assertSet('ir.position.leg_rules.all', ['stop' => ['unit' => 'pct', 'value' => 40], 'then' => 'to_cost']);
        $this->assertArrayNotHasKey('leg_stop', $b->get('ir')['position']);
        $m = $this->exitStep('short_straddle', 'mcx')->call('setLegMode', 'own')->call('toggleLeg', '1', 'again');
        $this->assertGreaterThan('20:00', $m->get('ir')['position']['legs'][0]['exit']['again']['until']);
        $this->assertSame([], app(IrValidator::class)->validate($m->get('ir')));
    }

    public function test_change_in_builder_shows_and_keeps_everything_the_version_has(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $ir = json_decode((string) file_get_contents(base_path('tests/e2e/held_rule.json')), true);
        $ir['days'] = ['tue', 'thu'];
        $open = fn (array $ir) => Livewire::withQueryParams(['draft' => app(\App\Domain\PublicLab\Actions\SaveBuiltRule::class)($ir)->id])->actingAs($owner)->test(StrategyBuilder::class);

        $b = $open($ir)->assertSet('stage', 'review')->call('goStep', 'exit');
        $this->assertSame(2, substr_count($b->html(), 'aria-expanded="true" wire:click="$set(\'legOpen\''));  // both legs' numbers in view, on a phone too
        $b->assertSeeHtml('id="lg-1-stop"')->assertSeeHtml('id="lg-2-target"')
            ->call('toCheck')->assertDontSeeHtml('>before_expiry_days<')->assertSee('Days before expiry')->assertSee('never below')
            ->assertSee('Leg 2: stop at 150% against it');
        $b->call('changeMarket')->assertSet('pickSize', 'NATGASMINI')->call('startBuilding')->call('toStart')->call('toExits')->call('toReview');
        $this->assertSame($ir['days'], $b->get('ir')['days']);  // "Change market" and back put every weekday on
        $this->assertEquals($ir['position'], $b->get('ir')['position']);

        $ir['position']['exits'] = [];
        foreach ([0, 1] as $i) {
            unset($ir['position']['legs'][$i]['exit']);
        }
        $this->assertSame([], $open($ir)->call('toExits')->get('ir')['position']['exits'] ?? []);  // held to expiry: no ₹3,000 / ₹2,000 put in
    }

    public function test_when_to_exit_is_the_end_of_the_story_with_money_in_rupees_by_default(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $v = app(IrValidator::class);

        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('chooseTrade', 'options')->call('startBuilding')->call('useTemplate', 'short_straddle')
            ->call('toRule')->call('startKind', 'time')->call('toExits')->assertSet('stage', 'exit')->assertSet('money', 'inr')
            ->assertSee('When to exit?')->assertSee('Step 4 of 5')->assertSee('Count money on')
            ->assertSet('ir.position.exits', [['kind' => 'profit_inr', 'value' => 3000], ['kind' => 'loss_inr', 'value' => 2000]])
            ->assertSet('ir.exit.0.params.at', '15:15')->assertSet('ir.stop.params.at', 'none')
            ->assertSee('Close</b> the whole trade when profit reaches ₹3,000, loss reaches ₹2,000, or at 15:15 IST, whichever comes first.', false)
            ->call('toggleExit', 'lock')->assertSee('Once profit passes ₹1,500, never let it fall below ₹500.')
            ->call('setLegMode', 'all')->call('setLeg', 'all', 'stop.value', '30')->call('setLeg', 'all', 'then', 'to_cost')
            ->assertSet('ir.position.leg_rules.all', ['stop' => ['unit' => 'pct', 'value' => 30], 'then' => 'to_cost'])
            ->assertSee('Each leg: stop at 30% against it, then the others move to cost.')
            ->call('toggleExit', 'expiry')->assertSee('Close 1 day before expiry.')
            ->call('toggleExit', 'held')->call('toggleExit', 'against')->assertSet('ir.stop.params', ['at' => 'points', 'points' => 100, 'offset_pts' => 0])
            ->assertSet('ir.target.params.kind', 'points')->assertSee('NIFTY moves 100 points either way')
            ->assertSee('"leg_rules"');
        $this->assertSame([], $v->validate($b->get('ir')));
        $b->call('toggleExit', 'half')->assertSee('needs 2 or more lots on every leg');  // one lot a leg: stays off
        $this->assertNotContains('half_inr', array_column($b->get('ir')['position']['exits'], 'kind'));
        $b->set('ir.position.legs.0.lots', 2)->set('ir.position.legs.1.lots', 2)->call('toggleExit', 'half')->assertSee('Take half off at ₹1,500 profit.');
        $this->assertSame([], $v->validate($b->get('ir')));

        $b->call('setMoney', 'pct')->assertSet('money', 'pct')->assertSee('profit reaches 50% of the premium')
            ->assertSee('Once profit passes 40% of the premium, never let it fall below 10%.');
        $this->assertContains('lock_pct_of_premium', array_column($b->get('ir')['position']['exits'], 'kind'));
        $b->call('setMoney', 'inr')->call('toCheck')->assertSet('stage', 'build')->call('toExits')->assertSet('stage', 'exit')
            ->assertSet('money', 'inr');  // exits kept: no defaults on a second visit

        $sided = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('chooseTrade', 'options')->call('startBuilding')->call('useTemplate', 'buy_one')
            ->call('toRule')->call('startKind', 'time')->call('addWay', 'long')->call('addLine', 0, 'rsi_level')
            ->call('addWay', 'short')->call('addLine', 1, 'rsi_level')->set('ir.ways.1.all.0.params.side', 'below')
            ->call('toExits')->call('setMoney', 'pts')->assertSet('ir.target.params.kind', 'points')->assertSet('ir.stop.params.at', 'points')
            ->assertSee('NIFTY moves 100 points your way')->assertSee('50 points against you')
            ->call('toggleExit', 'flip')->assertSee('or the signal flips, whichever comes first.');
        $this->assertSame([], $v->validate($sided->get('ir')));
        $this->assertSame('pts', StrategyBuilder::moneyOf($sided->get('ir')));

        $gold = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->call('startBuilding')
            ->call('toExits')->assertSet('stage', 'exit')->assertSee('Step 5 of 6')->assertDontSee('Count money on')->assertDontSee('Near expiry')
            ->call('toggleExit', 'breakeven')->call('toggleExit', 'trail_atr')->assertCount('ir.manage', 2)
            ->call('toggleExit', 'flip')->assertCount('ir.exit', 0)  // no Buy-if and Sell-if boxes: nothing to flip to
            ->call('toggleExit', 'target')->assertSet('ir.target.params.kind', 'none')->call('toggleExit', 'target')->assertSet('ir.target.params.r', 2);
    }

    public function test_your_trade_start_to_end_shows_the_story_red_points_and_saves_and_backtests(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'nse')->call('chooseTrade', 'options')->call('startBuilding')->call('useTemplate', 'short_straddle')
            ->call('toRule')->call('toExits')->call('toReview')->assertSet('stage', 'review')
            ->assertSee('Your trade, start to end')->assertSee('Step 5 of 5')->assertSee('Trade numbers')
            ->assertSee('Red = missing. Tap it to go to that step.')->assertSee('→ Step 3')->assertSee('Save and backtest')
            ->assertSee('Live unlocks when')->assertSee('30 trades on paper');
        $b->call('saveAndTest')->assertSet('draftId', null)->assertSee('Not saved yet:');  // red points: nothing saved, and it says why
        $b->call('goStep', 'start')->assertSet('stage', 'start')->call('startKind', 'time')->call('toReview')
            ->assertSee('Every part is ready.')->assertSee('Close the whole trade when profit reaches ₹3,000');
        $b->set('ir.name', '')->assertSee('Give it a name.')->set('ir.name', 'NIFTY 09:20 straddle');
        $b->call('saveAndTest')->assertHasNoErrors();
        $draft = \App\Domain\PublicLab\Models\LabRuleDraft::findOrFail($b->get('draftId'));
        $this->assertSame(\App\Domain\PublicLab\Enums\LabDraftStatus::Approved, $draft->status);
        $run = \App\Domain\Strategy\Models\StrategyTestRun::where('strategy_version_id', $draft->strategy_version_id)->sole();
        $this->assertSame(['nifty', 'official'], [$run->market, $run->kind]);
        $b->assertSee('Saved ✓ Waiting for the T40')->assertSee('It starts in a few seconds.');
        $b->call('saveAndTest');  // the same rule again: same draft, same version, the official test is not queued twice
        $this->assertSame(1, \App\Domain\Strategy\Models\StrategyTestRun::count());
        $this->assertSame(1, LabRuleDraft::count());
        $draft->update(['ir' => json_decode(json_encode(self::reorder($draft->ir)), true)]);  // MySQL's JSON column reorders keys
        $b->set('draftId', null)->call('saveAndTest')->assertSet('draftId', $draft->id)->assertSee('Saved ✓');  // found again by content
        $this->assertSame(1, LabRuleDraft::count());

        // a failed test (e.g. stopped after 45 min) offers "Test again", which queues one new official run (live 23 Dec 2026)
        $run->update(['status' => 'failed', 'error' => 'Stopped: no result after 45 minutes']);
        $b->call('toReview')->assertSee('The backtest failed')->assertSee('Test again')->call('saveAndTest');
        $this->assertSame(2, \App\Domain\Strategy\Models\StrategyTestRun::count());
        \App\Domain\Strategy\Models\StrategyTestRun::where('id', '!=', $run->id)->delete();

        $run->update(['status' => 'done', 'result' => ['trades' => 2, 'money' => ['trades' => 2, 'wins' => 1, 'net_inr' => 720.5, 'worst_drawdown_inr' => -1120],
            'trade_list' => [['entry_ms' => 1765770000000, 'conf_ms' => 1765770000000, 'side' => 'long', 'net_inr' => 1840.5, 'position_exit' => 'profit_inr'],
                ['entry_ms' => 1765856400000, 'conf_ms' => 1765856400000, 'side' => 'long', 'net_inr' => -1120, 'position_exit' => 'leg_stops']]]]);
        $b->call('$refresh')->assertSee('After the backtest')->assertSee('+₹721')->assertSee('−₹1,120')->assertSee('Leg stops')->assertSee('story ›')
            ->assertSee('Sentinel opens the legs on the live option chain');
        $b->call('paperStage', true)->assertHasNoErrors();  // option legs go on paper too (owner 21 Dec 2026)
        $this->assertSame(\App\Domain\Strategy\Enums\StrategyStage::Paper, \App\Domain\Strategy\Models\StrategyStageChange::current($draft->strategy_version_id, 'nifty')->stage);
        $file = \App\Domain\Strategy\Support\PaperRecord::dir().'/v'.$draft->strategy_version_id.'__nifty.json';
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, json_encode(['unit' => 'inr', 'summary' => ['trades' => 3, 'win_pct' => 66.7, 'net_inr' => 2410.4], 'trades' => []]));
        $b->call('$refresh')->assertSee('On paper: 3 trades so far')->assertSee('+₹2,410 after charges')->assertSee('Pause paper trading');
        $this->assertFileExists($this->tmp.'/storage/bot-sentinel/strategy-ir/nifty-0920-straddle.v'.$draft->strategy_version_id.'.json');
    }

    private static function reorder(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            krsort($v, SORT_STRING);
        }

        return array_map(fn ($x) => self::reorder($x), $v);
    }

    public function test_every_market_pack_asset_is_known_to_its_owners(): void
    {
        $markets = json_decode((string) file_get_contents(base_path('contracts/strategy_vocabulary.json')), true)['markets'];
        foreach (\App\Domain\StrategyCompiler\Blocks\MarketPacks::packs() as $p) {
            $this->assertNotSame('', \App\Domain\StrategyCompiler\Blocks\MarketPacks::hoursWords($p));
            foreach ($p['assets'] as $a) {
                foreach ($a['trades'] as $t) {
                    $this->assertArrayHasKey($t, \App\Domain\StrategyCompiler\Blocks\MarketPacks::trades(), $a['id']);
                }
                if ($a['status'] !== 'built') {
                    continue;
                }
                $this->assertContains($a['market'], $markets, $a['id']);
                $this->assertArrayHasKey($a['market'], \App\Domain\Strategy\Actions\QueueTestRun::MARKETS, $a['id'].' has test data');
                if (in_array('options', $a['trades'], true)) {
                    $this->assertNotNull(\App\Domain\StrategyCompiler\Blocks\OptionCatalog::underlyingOfMarket($a['market']), $a['id'].' options');
                }
            }
        }
        foreach (\App\Domain\StrategyCompiler\Blocks\MarketPacks::timeframes() as $tf) {
            $this->assertContains($tf, app(\App\Domain\StrategyCompiler\Blocks\Vocabulary::class)->timeframes());
        }
    }

    public function test_a_rule_built_from_blank_reads_in_plain_words_and_saves_as_a_draft_ready_to_approve(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('stage', 'build')
            ->set('ir.name', 'Asia box break')
            ->call('addStep', 'box')
            ->set('ir.setup.0.window.from', '00:00')->set('ir.setup.0.window.to', '06:00')
            ->call('addStep', 'break')
            ->set('ir.setup.1.params.level', 'a')
            ->set('ir.target.params.r', '1.5')
            ->call('addPart', 'exit')->set('ir.exit.0.params.at', '16:00')
            ->assertSee('In plain words')->assertSee('Ready to test')
            ->call('save')->assertRedirect();

        $d = LabRuleDraft::sole();
        $this->assertSame(SaveBuiltRule::MODEL, $d->model);
        $this->assertSame(LabDraftStatus::Pending, $d->status);
        $this->assertSame([], $d->errors);
        $this->assertSame('asia-box-break', $d->ir['key']);
        $this->assertSame('b', $d->ir['direction_from']);
        $this->assertSame(3, $d->ir['setup'][1]['within_bars']);
        $this->assertSame(1.5, $d->ir['target']['params']['r']);
    }

    public function test_a_rule_saved_from_the_builder_opens_on_its_story_not_the_old_page(): void
    {
        // owner 21 Dec 2026, ?draft=30 "it is old, fix it": a builder rule opens on Step 5 with a Change link per step
        $owner = User::factory()->create(['is_super_admin' => true]);
        $ir = json_decode((string) file_get_contents(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $d = LabRuleDraft::create(['model' => 'builder', 'file_hash' => str_repeat('c', 64), 'ir' => $ir, 'status' => LabDraftStatus::Approved, 'errors' => [], 'not_fitting' => []]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->assertSet('stage', 'review')->assertSee('Your trade, start to end')->assertSet('pickPack', 'nse')
            ->call('goStep', 'exit')->assertSet('stage', 'exit');
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('start', 'draft:'.$d->id)->assertSet('stage', 'review');
    }

    public function test_an_approved_draft_is_never_changed_the_builder_saves_a_new_draft_with_the_same_key(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $old = LabRuleDraft::create(['file_hash' => str_repeat('a', 64), 'ir' => RuleBlocksTest::londonPullback(), 'status' => LabDraftStatus::Approved, 'errors' => [], 'not_fitting' => []]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $old->id])
            ->assertSee('saving makes a new draft')
            ->set('ir.name', 'London pullback, 2 R')
            ->set('ir.target.params.r', '2')
            ->call('save');

        $this->assertSame(1, $old->fresh()->ir['target']['params']['r']);
        $new = LabRuleDraft::latest('id')->first();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame($old->ir['key'], $new->ir['key']);
        $this->assertSame(2, $new->ir['target']['params']['r']);
        $this->assertSame(LabDraftStatus::Pending, $new->status);
    }

    public function test_a_candle_pair_then_its_break_on_nifty_is_a_rule_ready_to_test(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class)->assertSee('Start building a strategy')->call('choosePack', 'nse')->call('chooseTrade', 'futures')->call('startBuilding')->assertSet('stage', 'start')->call('toExits')->call('toCheck')->assertSee('NSE · NIFTY 50')
            ->set('ir.name', 'Traffic light')->set('ir.market', 'nifty')->set('ir.tf', '1m')->set('ir.tz', 'Asia/Kolkata')
            ->call('addStep', 'candle_pair')->assertSet('ir.setup.0.window', ['session' => 'nse_day'])->call('timing', 0, 'window')
            ->set('ir.setup.0.window.from', '09:15')->set('ir.setup.0.window.to', '15:00')
            ->call('addStep', 'break')->set('ir.setup.1.params.level', 'a')->set('ir.setup.1.params.tf', '1m')
            ->set('ir.stop.params.at', 'level')->set('ir.stop.params.level', 'a.near')
            ->set('ir.day_limits.after_losses.count', '2')->set('ir.day_limits.after_losses.tf', '5m')
            ->set('ir.day_limits.max_consecutive_losses', '3')
            ->assertSee('After 2 losing trades the steps use 5M candles for the rest of the day; no new trade after 3 losses in a row')
            ->assertSee('one red and one green in either order')->assertSee('Ready to test')
            ->call('save');

        $d = LabRuleDraft::sole();
        $this->assertSame([], $d->errors);
        $this->assertSame(['tf' => '1m', 'colours' => 'either', 'skip_first' => 1], $d->ir['setup'][0]['params']);
        $this->assertSame(['at' => 'level', 'level' => 'a.near', 'offset_pts' => 0], $d->ir['stop']['params']);
        $this->assertSame(['max_consecutive_losses' => 3, 'after_losses' => ['count' => 2, 'tf' => '5m']], $d->ir['day_limits']);
    }

    public function test_an_ema_touch_with_candle_shapes_and_no_zigzag_is_a_rule_ready_to_test(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('stage', 'build')
            ->set('ir.name', 'TLM Strategy Pro')->set('ir.market', 'xau')->set('ir.tf', '1m')
            ->call('addStep', 'ema')
            ->set('ir.setup.0.window.from', '00:00')->set('ir.setup.0.window.to', '23:59')
            ->set('ir.setup.0.params.tf', '1m')->set('ir.setup.0.params.period', '16')
            ->set('ir.setup.0.params.condition', 'touch_with_direction')
            ->call('toggleChoice', 'ir.setup.0.params.patterns', 'doji')->call('toggleChoice', 'ir.setup.0.params.patterns', 'pin')
            ->call('toggleChoice', 'ir.setup.0.params.patterns', 'hammer')->call('toggleChoice', 'ir.setup.0.params.patterns', 'pin')
            ->call('toggleChoice', 'ir.setup.0.params.patterns', 'strong')
            ->set('ir.setup.0.params.min_away_atr', '1')
            ->set('ir.setup.0.params.cross_bars', '30')->set('ir.setup.0.params.max_crosses', '2')
            ->set('ir.direction_from', 'a')
            ->set('ir.stop.params.at', 'signal_candle')->set('ir.target.params.r', '10')
            ->assertSee('stays on one side after its candle touches')
            ->assertSee('no zigzag: the close crossed the EMA at most 2 times in the last 30 candles')
            ->assertSee('Ready to test')
            ->call('save');

        $d = LabRuleDraft::sole();
        $this->assertSame([], $d->errors);
        $this->assertSame(['tf' => '1m', 'period' => 16, 'condition' => 'touch_with_direction', 'patterns' => ['doji', 'hammer', 'strong'],
            'min_away_atr' => 1, 'cross_bars' => 30, 'max_crosses' => 2], $d->ir['setup'][0]['params']);
    }

    public function test_the_owner_asks_for_a_missing_piece_from_the_video_or_in_his_words_once(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $d = LabRuleDraft::create(['file_hash' => str_repeat('b', 64), 'ir' => RuleBlocksTest::londonPullback(), 'status' => LabDraftStatus::NeedsPerson,
            'errors' => [], 'not_fitting' => ['two candles of opposite colour side by side'],
            'transcript' => [['at' => '7:06', 'text' => 'Mark the high and low of a red candle followed by a green one.']]]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->assertSee('Not in the builder yet')->assertSee('What the video says (1)')
            ->call('askLine', 't', 0)->call('askLine', 't', 0)
            ->call('askLine', 'n', 0)
            ->set('missing', 'x')->call('askPiece')->assertHasErrors('missing')
            ->set('missing', 'exit when the candle closes back inside the range')->call('askPiece')
            ->assertSee('Pieces asked for');

        $this->assertSame(3, RulePieceRequest::count());
        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])->call('save');
        $this->assertSame(LabDraftStatus::Pending, $d->fresh()->status);
        $this->assertSame('Tested without: two candles of opposite colour side by side', $d->fresh()->note);
        $this->assertSame('7:06', RulePieceRequest::where('text', 'like', 'Mark%')->value('video_at'));
        $id = RulePieceRequest::first()->id;
        $this->artisan('lab:pieces', ['action' => 'added', 'id' => $id, 'block' => 'candle_pair'])->assertSuccessful();
        $this->assertSame('added', RulePieceRequest::find($id)->status);
    }

    private function fakeJobs(): BuilderJobs
    {
        $fake = new class extends BuilderJobs
        {
            public array $pushed = [];

            public array $answers = [];

            protected function push(array $job): ?string
            {
                $job['id'] = 'j'.count($this->pushed);
                $this->pushed[] = $job;

                return $job['id'];
            }

            public function result(string $id): ?array
            {
                return $this->answers[$id] ?? null;
            }
        };
        $this->app->instance(BuilderJobs::class, $fake);

        return $fake;
    }

    /** Owner 25 Dec 2026, "proper testing" of the Start step: every clock time you can type is right, or said and fixed in one tap. */
    public function test_a_start_at_a_time_says_when_the_market_is_shut_and_takes_the_rules_candles(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $errors = fn ($b, string $part) => array_values(array_filter(app(IrValidator::class)->validate($b->get('ir')), fn ($e) => str_starts_with($e, $part)));
        foreach (['nse' => ['nifty', ['09:15', '09:20', '15:29'], ['', '09:14', '15:30', '23:59'], '09:20'],
            'mcx' => ['mcx_crude', ['09:00', '09:05', '23:54'], ['', '08:59', '23:55'], '09:05'],
            'crypto' => [null, ['00:00', '08:00', '23:59'], [''], null]] as $pack => [$asset, $good, $bad, $fixed]) {
            $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack);
            if ($asset !== null) {
                $b->set('pickAsset', $asset)->set('pickTrade', 'options');
            }
            $b->set('pickTf', '1h')->call('startBuilding')->call('toStart')->call('startKind', 'time');
            $this->assertSame($fixed ?? '08:00', $b->get('ir.setup.0.window.from'), $pack);
            $this->assertSame('1h', $b->get('ir.setup.0.params.tf'), 'the ATR stop is measured on the rule\'s own candles');
            $b->set('ir.tf', '15m');
            $this->assertSame('15m', $b->get('ir.setup.0.params.tf'));
            foreach ($good as $at) {
                $b->set('ir.setup.0.window.from', $at)->assertDontSee('would never start')->assertDontSee('Pick the time the trade starts');
                $this->assertSame([], $errors($b, 'setup'), "{$pack} {$at}");
            }
            foreach ($bad as $at) {
                $b->set('ir.setup.0.window.from', $at)->assertSee($at === '' ? 'Pick the time the trade starts.' : "The market is closed at {$at} IST, so the trade would never start.");
                $this->assertCount(1, $errors($b, 'setup'), "{$pack} {$at}");
            }
            $b->assertDontSee('{from, to}');
            if ($fixed === null) {
                $b->set('ir.setup.0.window.from', '08:00')->assertSee('Sat only')->call('setDays', 'all');
                $this->assertSame('Every day, at most 1 trade a day.', app(IrRenderer::class)->trigger($b->get('ir'), true)['guard']);
            } else {
                $b->assertSee("Start at {$fixed}")->assertDontSee('Sat only');
                $k = array_search($errors($b, 'setup')[0], app(IrValidator::class)->validate($b->get('ir')), true);
                $b->call('fix', $k)->assertDontSee('would never start');
                $this->assertSame($fixed, $b->get('ir.setup.0.window.from'));
                $b->call('toExits')->set('ir.exit', [['block' => 'time_exit', 'params' => ['at' => '08:00']]])->assertSee('so the trade would never close then');
            }
            $b->call('toExits')->set('ir.setup.0.window.from', '15:20')->set('ir.exit', [['block' => 'time_exit', 'params' => ['at' => '15:15']]]);
            $this->assertStringContainsString('the next trading day', app(IrRenderer::class)->ending($b->get('ir'))['close']);
            $b->set('ir.exit.0.params.at', '15:25');
            $this->assertStringNotContainsString('next trading day', app(IrRenderer::class)->ending($b->get('ir'))['close']);
        }
    }

    public function test_an_indicator_starts_wrong_numbers_are_said_and_fixed_in_one_tap_on_every_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $bad = ['ema' => ['period' => ['', 1, 1001]], 'rsi' => ['period' => ['', 101], 'level' => ['', 0, 100]], 'ema_cross' => ['fast' => ['', 21, 1], 'slow' => ['', 5, 1001]],
            'macd_cross' => ['fast' => ['', 26, 201], 'slow' => ['', 12], 'signal' => ['', 1]], 'supertrend_flip' => ['period' => ['', 101], 'mult' => ['', 0, 11]],
            'bands_break' => ['period' => ['', 1], 'std' => ['', 0, 6]], 'trend_line' => ['touches' => ['', 1, 7], 'swing' => ['', 1, 21]], 'structure' => ['swing' => ['', 1, 21]],
            'candle_shape' => ['min_atr' => [-1, 11]], 'zone' => ['touches' => ['', 1, 7], 'height_atr' => [0, 4], 'swing' => ['', 1, 21]]];
        foreach (['nse' => 'nifty', 'mcx' => 'mcx_crude', 'crypto' => null] as $pack => $asset) {
            $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack);
            if ($asset !== null) {
                $b->set('pickAsset', $asset)->set('pickTrade', 'options');
            }
            $b->set('pickTf', '15m')->call('startBuilding')->call('toStart');
            $setup = fn () => array_values(array_filter(app(IrValidator::class)->validate($b->get('ir')), fn ($e) => str_starts_with($e, 'setup')));
            foreach ($bad as $block => $fields) {
                foreach ($fields as $field => $values) {
                    foreach ($values as $v) {
                        $b->call('startKind', $block)->assertDontSee('role="alert"', false);
                        $this->assertSame([], $setup(), "{$pack} {$block}: the starting numbers work");
                        $b->set("ir.setup.0.params.{$field}", $v);
                        $this->assertTrue(str_contains($b->html(), 'role="alert"'), "{$pack} {$block} {$field} {$v}");
                        $b->assertDontSee('is required');
                        $this->assertCount(1, $setup(), "{$pack} {$block} {$field} {$v}");
                        $b->call('fix', array_search($setup()[0], app(IrValidator::class)->validate($b->get('ir')), true))->assertDontSee('role="alert"', false);
                        $this->assertSame([], $setup(), "{$pack} {$block} {$field} {$v} after its fix");
                    }
                }
            }
            $b->call('startKind', 'ema_cross')->set('ir.setup.0.params.fast', 50)->assertSee('The fast EMA must be the smaller number: 50 is not under 21.')->assertSee('Use 21 and 50');
            $b->call('startKind', 'ema')->set('ir.setup.0.params.period', 1000)->assertDontSee('role="alert"', false);
            $b->call('startKind', 'rsi')->set('ir.setup.0.params.level', 70)->assertSee('Buy when the RSI crosses up through 70, sell when it crosses down through 30.');
            $b->call('startKind', 'bands_break')->assertSee('trade against the move');
        }
    }

    public function test_a_daily_level_start_that_can_never_happen_says_so(): void
    {
        $b = Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))->test(StrategyBuilder::class)->call('choosePack', 'crypto')
            ->set('pickTf', '1d')->call('startBuilding')->call('toStart')->call('startKind', 'level')->assertDontSee('never happen');
        $b->set('ir.setup.0.params.items', ['open:day'])->assertSee('This start can never happen: today');
        $b->set('ir.setup.0.params.items', ['open:day', 'lvl:prev_day'])->assertDontSee('never happen')->assertSee('a daily candle never starts a trade from them');
        $b->set('ir.setup.0.params.items', ['lvl:prev_day'])->set('ir.setup.0.params.what', 'bounce')->assertSee('This start can never happen: an earlier day');
        $b->set('ir.setup.0.params.items', ['lvl:prev_week'])->assertDontSee('never');
        $b->set('ir.setup.0.params.items', ['open:day'])->set('ir.setup.0.params.tf', '15m')->assertDontSee('never happen');
        $b->call('startKind', 'zone')->set('ir.setup.0.params.tf', '1d')->assertSee('first reads 384 past trading days');
        $b->call('startKind', 'structure')->set('ir.setup.0.params.tf', '1d')->assertSee('first reads 300 past trading days');
    }

    public function test_a_daily_start_says_when_its_trade_begins(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        foreach (['nse' => ['nifty', 'at the next open, 09:15 IST.', "The day's last 4-hour candle"], 'mcx' => ['mcx_crude', 'at the next open, 09:00 IST.', "The day's last 4-hour candle"],
            'crypto' => [null, 'its trade starts at 00:00 London', null]] as $pack => [$asset, $said, $four]) {
            $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack);
            if ($asset !== null) {
                $b->set('pickAsset', $asset)->set('pickTrade', 'options');
            }
            $b->set('pickTf', '15m')->call('startBuilding')->call('toStart')->call('startKind', 'ema')->assertDontSee('data-note', false);
            $b->set('ir.setup.0.params.tf', '1d')->assertSee($said)->assertSee('after 3 days is closed then');
            $b->set('ir.setup.0.params.tf', '4h')->assertDontSee('daily candle');
            $four === null ?: $b->assertSee($four);
            $b->set('ir.setup.0.params.tf', '1h')->assertDontSee('data-note', false);
        }
    }

    public function test_a_nifty_rule_trades_option_legs_from_the_libraries_and_saves_as_rule_format_v2(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('stage', 'build')
            ->assertDontSee('What you trade')  // gold has no options in the library: the page stays as it was
            ->set('ir.name', '0920 straddle')->set('ir.market', 'nifty')->set('ir.tf', '5m')->set('ir.tz', 'Asia/Kolkata')
            ->assertSee('What you trade')->assertSee('NIFTY chart')
            ->call('addStep', 'at_time')->set('ir.setup.0.window', ['session' => 'nse_day'])->set('ir.setup.0.params.after_min', '5')
            ->call('useTemplate', 'short_straddle')
            ->assertSee('Change the legs')->call('toTrade')->assertSet('stage', 'trade')->assertSee('Short straddle')->assertSee('Open the option chain')->call('toRule')->call('toExits')->call('toCheck')->set('ir.position.exits', [])->set('ir.exit', [])
            ->set('ir.entry.params', ['type' => 'close'])->set('ir.stop.params', ['at' => 'none'])->set('ir.target.params', ['kind' => 'none'])
            ->call('addPart', 'exit')->set('ir.exit.0.params.at', '15:15')
            ->call('addPositionExit', 'loss_inr')->set('ir.position.exits.0.value', '4000')
            ->assertSee('no direction needed: each leg keeps its own type')
            ->assertSee('What you trade')->assertSee('Out when the whole position loses ₹4000')
            ->assertSee('Ready to test');
        $this->assertSame(2, $b->get('ir.ir_version'));

        $b->dispatch('builder-add-leg', side: 'buy', kind: 'CE', n: 6, expiry: 'week', en: 0)
            ->set('ir.position.legs.2.strike.rule', 'delta')->set('ir.position.legs.2.strike.delta', '0.15');
        $leg = $b->get('ir.position.legs.2');
        $this->assertSame(['side' => 'buy', 'kind' => 'CE', 'lots' => 1, 'strike' => ['rule' => 'delta', 'delta' => 0.15, 'multiple' => 0], 'expiry' => ['rule' => 'week', 'n' => 0]], $leg);
        $this->assertArrayNotHasKey('template', $b->get('ir.position'));
        $b->call('removeLeg', 2)->call('save');

        $d = LabRuleDraft::sole();
        $this->assertSame([], $d->errors);
        $this->assertSame(2, $d->ir['ir_version']);
        $this->assertSame(['instrument' => 'options', 'underlying' => 'nifty', 'legs' => \App\Domain\StrategyCompiler\Blocks\OptionCatalog::template('short_straddle')['legs'],
            'exits' => [['kind' => 'loss_inr', 'value' => 4000]]], $d->ir['position']);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])->call('tradeChart')
            ->assertSet('ir.ir_version', 1)->assertSet('ir.stop.params.at', StrategyBuilder::makes($d->ir, 'candle') ? 'signal_candle' : 'atr');
    }

    public function test_the_payoff_asks_sentinel_for_the_legs_on_the_newest_chain_and_hands_them_to_the_page(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $jobs = $this->fakeJobs();
        $ir = json_decode((string) file_get_contents(base_path('contracts/samples/strategy_ir_v2_straddle_920.json')), true);
        $pay = Livewire::actingAs($owner)->test(BuilderPayoff::class, ['ir' => $ir])->set('due', 1.0)->call('tick');
        $this->assertSame(['kind' => 'legs', 'user' => $owner->id, 'ir' => ['market' => 'nifty', 'position' => $ir['position']], 'id' => 'j0'], $jobs->pushed[0]);
        $answer = ['ok' => true, 'at_ms' => 1765800000000, 'spot' => 26010.0, 'up' => [['n' => 1, 'kind' => 'CE', 'strike' => 26000.0]], 'chain' => []];
        $jobs->answers['j0'] = $answer;
        $pay->call('tick')->assertDispatched('builder-legs', fn ($name, $params) => ($params['legs']['up'][0]['kind'] ?? null) === 'CE' && $params['legs']['at_ms'] === 1765800000000)->assertSee('Payoff');

        $bad = $ir;
        $bad['position']['legs'][0]['lots'] = 0;
        $pay->dispatch('builder-rule', ir: $bad)->set('due', 1.0)->call('tick')->assertSee('Fix the legs first: leg 1: lots must be 1 to 100.');
        $this->assertCount(1, $jobs->pushed);
    }

    public function test_a_video_link_is_read_by_sentinel_and_its_draft_opens_in_the_builder(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $jobs = $this->fakeJobs();
        $box = Livewire::actingAs($owner)->test(BuilderVideo::class)
            ->assertSee('5 of 5 left today')
            ->set('url', 'https://example.com/clip')->call('read')
            ->assertSee('That is not a YouTube video link.')
            ->set('url', 'https://youtu.be/CuIcWFIrtRM?si=abc')->call('read')
            ->assertSee('Reading the video');
        $this->assertSame(['kind' => 'video', 'user' => $owner->id, 'url' => 'https://www.youtube.com/watch?v=CuIcWFIrtRM', 'id' => 'j0'], $jobs->pushed[0]);

        $jobs->answers['j0'] = ['ok' => null, 'status' => 'reading'];
        $box->call('tick')->assertNoRedirect();
        $jobs->answers['j0'] = ['ok' => true, 'draft_id' => 42];
        $box->call('tick')->assertRedirect(route('system.strategy-builder', ['draft' => 42]));
        $this->assertSame('CuIcWFIrtRM', BuilderVideo::youtubeId('https://www.youtube.com/watch?feature=x&v=CuIcWFIrtRM'));
        $this->actingAs($owner)->get('/admin/system/strategy-builder')->assertSee('Start building a strategy')->assertSee('Start from a video')->assertDontSee('On the chart');
    }

    public function test_the_chart_is_asked_after_a_change_and_shows_the_examples_or_the_step_no_day_passed(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $jobs = $this->fakeJobs();
        $ir = RuleBlocksTest::londonPullback();
        $chart = Livewire::actingAs($owner)->test(BuilderChart::class, ['ir' => $ir])
            ->set('due', 1.0)->call('tick');
        $this->assertSame('preview', $jobs->pushed[0]['kind']);
        $this->assertSame($ir, $jobs->pushed[0]['ir']);

        $jobs->answers['j0'] = ['ok' => true, 'setups' => 7, 'wins' => 3, 'net_r' => 2.5, 'days' => 30,
            'examples' => [['r' => 2.1, 'side' => 'long', 'entry_ms' => 1765800000000, 'story' => ['steps' => []], 'bars' => [[1765800000000, 1, 2, 0.5, 1.5]]]]];
        $chart->call('tick')->assertDispatched('builder-preview')->assertSee('7 setups')->assertSee('Win +2.1 R');

        $ir['target']['params']['r'] = 3;
        $chart->dispatch('builder-rule', ir: $ir)->set('due', 1.0)->call('tick');
        $this->assertSame(3, $jobs->pushed[1]['ir']['target']['params']['r']);
        $chart->dispatch('builder-rule', ir: RuleBlocksTest::londonPullback());  // changed again before the answer came
        $jobs->answers['j1'] = ['ok' => true, 'setups' => 0, 'wins' => 0, 'net_r' => 0, 'days' => 30, 'stuck_at' => 1, 'examples' => []];
        $chart->call('tick')->assertSee('7 setups')->assertDontSee('no day got past');  // an answer for an older rule is not shown
        $chart->set('due', 1.0)->call('tick');
        $jobs->answers['j2'] = ['ok' => true, 'setups' => 0, 'wins' => 0, 'net_r' => 0, 'days' => 30, 'stuck_at' => 1, 'examples' => []];
        $chart->call('tick')->assertSee('no day got past')->assertSee('Step 2');
    }

    public function test_each_plain_words_line_says_if_it_is_from_the_video_or_our_choice(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $ir = RuleBlocksTest::londonPullback();
        $d = LabRuleDraft::create(['source_url' => 'https://www.youtube.com/watch?v=CuIcWFIrtRM', 'model' => 'gemini-flash-latest',
            'file_hash' => 'h1', 'summary' => 'x', 'raw' => json_encode(['ir' => $ir]), 'ir' => $ir, 'status' => LabDraftStatus::Pending,
            'marks' => ['target' => '3:56', 'stop' => '4:24'], 'choices' => [['at' => 'setup[0].window.from', 'question' => 'When does it start?']],
            'errors' => [], 'not_fitting' => []]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->assertSee('from the video 3:56')->assertSee('watch?v=CuIcWFIrtRM&amp;t=236', false)
            ->assertSee('our choice: the video is vague')
            ->set('ir.stop.params.offset_pts', 5)
            ->assertSee('changed from the video')->assertDontSee('from the video 4:24');
    }

    public function test_a_red_check_is_fixed_with_one_tap_and_the_picture_shows_the_rule(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $ir = RuleBlocksTest::asiaSweep();
        $d = LabRuleDraft::create(['source_url' => 'https://www.youtube.com/watch?v=slXmukKAOEg', 'model' => 'builder', 'file_hash' => 'h11',
            'summary' => 'Asia session', 'ir' => $ir, 'status' => LabDraftStatus::NeedsPerson, 'errors' => [], 'not_fitting' => []]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->assertSee('2 things to fix before it can be tested')
            ->assertSee('Step 1 (Sweep) points at “box.high”')->assertSee('Fix it for me')
            ->assertSee('missing “box”')
            ->call('fix', 0)
            ->assertSee('Ready to test')->assertDontSee('Fix it for me')
            ->assertSee('box high')->assertSee('pokes above, closes back inside')
            ->assertSet('ir.setup.0.block', 'box')->assertSet('ir.setup.1.window', ['from' => '19:00', 'to' => '23:00']);
    }

    public function test_an_ai_draft_that_forgot_a_step_is_mended_on_import_and_says_so(): void
    {
        $json = json_encode(['draft_version' => 1, 'url' => 'https://www.youtube.com/watch?v=slXmukKAOEg', 'model' => 'gemini-flash-latest',
            'summary' => 'Asia session', 'ir' => RuleBlocksTest::asiaSweep(), 'not_fitting' => [], 'choices' => [], 'marks' => []]);
        $d = app(ImportRuleDraft::class)($json);

        $this->assertSame([], $d->errors);
        $this->assertSame(LabDraftStatus::Pending, $d->status);
        $this->assertSame(['box', 's'], array_column($d->ir['setup'], 'id'));
        $this->assertTrue($d->choices[0]['auto']);
        $this->assertStringContainsString('The AI left this out, so the program did it: Add a Box step for 18:00–19:00', $d->choices[0]['question']);

        $owner = User::factory()->create(['is_super_admin' => true]);
        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])->assertSee('added for you: the AI left it out');
    }

    public function test_a_step_picks_a_session_from_the_global_list_of_its_market(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('stage', 'build')
            ->set('ir.name', 'Asia session')->set('ir.market', 'xau')->set('ir.tf', '1m')->set('ir.tz', 'America/New_York')
            ->call('addStep', 'box')
            ->call('timing', 0, 'session')->assertSet('ir.setup.0.window', ['session' => 'pre_tokyo'])
            ->assertSee('Pre-Tokyo range (Globex range)')->assertSee('Tokyo initial balance')->assertDontSee('NSE initial balance')
            ->set('ir.setup.0.window.session', 'tokyo_ib')->set('ir.setup.0.window.minutes', '30')
            ->assertSet('ir.setup.0.window.minutes', 30)
            ->assertSee('Tokyo initial balance (30 min) (now ')
            ->set('ir.market', 'nifty')->assertSee('NSE initial balance');
    }

    public function test_mark_levels_ticks_globex_and_tokyo_ib_and_a_sweep_watches_any_of_them(): void
    {
        // owner 18 Dec 2026: "it must mark Globex and Tokyo IB" (SB-4)
        $owner = User::factory()->create(['is_super_admin' => true]);
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->set('stage', 'build')
            ->set('ir.name', 'Asia session')->set('ir.market', 'xau')->set('ir.tf', '1m')->set('ir.tz', 'America/New_York')
            ->call('addStep', 'marks')->assertSet('ir.setup.0.params.items', ['lvl:prev_day'])
            ->assertSee("Today's sessions (ready once the session has ended)")->assertSee('previous trading day')->assertDontSee('NSE initial balance')
            ->assertSee('Open lines')->assertSee("today's open")->assertSee('Round numbers')->assertSee('every 25')
            ->call('toggleChoice', 'ir.setup.0.params.items', 'lvl:prev_day')
            ->call('toggleChoice', 'ir.setup.0.params.items', 'session:pre_tokyo')
            ->call('toggleChoice', 'ir.setup.0.params.items', 'session:tokyo_ib')
            ->assertSet('ir.setup.0.params.items', ['session:pre_tokyo', 'session:tokyo_ib'])
            ->call('addStep', 'sweep')->call('timing', 1, 'session')->set('ir.setup.1.window.session', 'asia')
            ->set('ir.setup.1.params.level', 'a')->set('ir.setup.1.params.tf', '1m')
            ->assertSee('Step 1 · Mark levels · any marked level')
            ->set('ir.direction_from', 'b')
            ->set('ir.entry.params.type', 'close')->set('ir.stop.params.at', 'signal_candle')
            ->set('ir.target.params.kind', 'level')->set('ir.target.params.level', 'a.far')
            ->assertSee("Mark levels: today's Pre-Tokyo range (Globex range) (now 18:00")
            ->assertSee('trades past any level marked in step 1')
            ->assertSee('1 Pre-Tokyo range (Globex range)')
            ->assertSee('Ready to test');
    }

    public function test_an_ai_draft_becomes_a_reading_set_from_its_vague_points(): void
    {
        $ir = RuleBlocksTest::asiaSweep();
        $json = json_encode(['draft_version' => 1, 'url' => 'https://www.youtube.com/watch?v=slXmukKAOEg', 'model' => 'gemini-flash-latest',
            'summary' => 'Asia session', 'family' => 'level_reaction', 'ir' => $ir, 'not_fitting' => [], 'marks' => [],
            'choices' => [['at' => 'setup[0].window.from', 'question' => 'When does the range start?', 'options' => ['18:00', '17:00']],
                ['at' => 'market', 'question' => 'Which market?', 'options' => ['xau', 'nifty']],
                ['at' => 'max_trades_per_day', 'question' => 'How many trades?', 'options' => ['5', '1']]],
            'alternatives' => [['label' => 'Sweep of the previous NY session instead', 'changes' => ['setup[0].params.level' => 'lvl:prev:ny_cash']]]]);
        $d = app(ImportRuleDraft::class)($json);

        $this->assertSame('level_reaction', $d->family);
        $labels = array_column($d->readings, 'label');
        $this->assertSame('The AI\'s reading of the video', $labels[0]);
        $this->assertContains('Sweep of the previous NY session instead', $labels);
        $this->assertContains('How many trades? → 1', $labels);
        $this->assertContains('Which market? → nifty', $labels);  // unsure which market: each is a reading, tested on its own data
        $this->assertSame(1, $d->readings[array_search('How many trades? → 1', $labels)]['ir']['max_trades_per_day']);
        $this->assertSame([], $d->readings[array_search('Sweep of the previous NY session instead', $labels)]['errors']);
        $this->assertLessThanOrEqual(8, count($d->readings));

        $this->artisan('lab:factory', ['action' => 'readings', 'id' => $d->id])->expectsOutputToContain('"key":"A"')->assertSuccessful();
        $f = tempnam(sys_get_temp_dir(), 'v');
        file_put_contents($f, json_encode(['result' => 'failed', 'best' => 'B']));
        $this->artisan('lab:factory', ['action' => 'verdict', 'id' => $d->id, 'file' => $f])->assertSuccessful();
        $this->assertSame('failed', $d->fresh()->verdict['result']);
    }

    public function test_a_videos_skip_checks_show_on_dont_trade_when_too(): void
    {
        // owner 28 Dec 2026: "it tells when not to trade, that screen we have": a skip check of Only if is said there as well
        $owner = User::factory()->create(['is_super_admin' => true]);
        $ir = RuleBlocksTest::asiaSweep();
        $ir['setup'] = [['id' => 's', 'block' => 'level', 'window' => ['session' => 'london', 'minutes' => 180], 'params' => ['tf' => '5m', 'what' => 'sweep', 'items' => ['session:asia'], 'confirm' => 'first']]];
        $ir['direction_from'] = 's';
        $ir['tf'] = '5m';
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'range_size', 'params' => ['range' => ['session:asia'], 'tf' => '1d', 'period' => 14, 'min_atr' => 0.2, 'max_atr' => 1.5]]]]];
        $d = LabRuleDraft::create(['source_url' => null, 'model' => 'builder', 'file_hash' => 'skip-1', 'summary' => 'Asia', 'ir' => $ir,
            'status' => LabDraftStatus::Pending, 'errors' => [], 'not_fitting' => []]);
        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->call('goStep', 'exit')
            ->assertSee('The Asian / Tokyo range is under 0.2 or over 1.5 × the daily ATR')->assertSee('set in Only if on the Start step');
    }

    public function test_the_engine_always_tries_both_sides_and_standard_exits(): void
    {
        $readings = app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)(RuleBlocksTest::asiaSweep(), [], [], 'The saved rule');
        $by = array_column($readings, null, 'label');
        $both = $by['Both sides: step 2 watches the high and the low, so buys and sells'] ?? null;
        $this->assertNotNull($both);
        $this->assertSame('box', $both['ir']['setup'][1]['params']['level']);  // step 1 is the box the program added
        $this->assertSame('box.far', $both['ir']['target']['params']['level']);  // the sells' "low" target = the far side
        $this->assertSame([], $both['errors']);
        $this->assertArrayHasKey('Target 2 R instead of the level', $by);
        $this->assertArrayHasKey('Stop 1 ATR from the entry instead of one candle', $by);
        $this->assertSame('The saved rule', $readings[0]['label']);

        $near = RuleBlocksTest::asiaSweep();  // draft 13: the AI aimed at the side the trade starts from
        $near['setup'] = [['id' => 'b', 'block' => 'box', 'window' => ['from' => '18:00', 'to' => '19:00'], 'params' => ['tf' => '1m']],
            ['id' => 's', 'block' => 'sweep', 'window' => ['from' => '19:00', 'to' => '23:00'], 'params' => ['tf' => '1m', 'level' => 'b']]];
        $near['target'] = ['block' => 'target', 'params' => ['kind' => 'level', 'level' => 'b.near']];
        $by = array_column(app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($near, [], [], 'The saved rule'), null, 'label');

        // 28 Dec 2026 (draft 83): the AI left out a setting the zone kind never uses; its default fills it, the reading is tested
        $ob = RuleBlocksTest::asiaSweep();
        $ob['setup'] = [['id' => 'z', 'block' => 'zone', 'window' => ['from' => '20:00', 'to' => '23:00'], 'params' => ['tf' => '5m', 'what' => 'bounce', 'zone' => 'order_block']]];
        $ob['direction_from'] = 'z';
        $ob['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]];
        $ob['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $first = app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($ob, [], [], 'The saved rule')[0];
        $this->assertSame([], $first['errors']);
        $this->assertSame(3, $first['ir']['setup'][0]['params']['touches']);

        // 28 Dec 2026 (draft 85): "Asian box 19:00–03:00" runs past midnight; the program puts the catalog's Asian session
        $night = RuleBlocksTest::asiaSweep();
        $night['setup'] = [['id' => 'a', 'block' => 'box', 'window' => ['from' => '19:00', 'to' => '03:00'], 'params' => ['tf' => '5m']],
            ['id' => 's', 'block' => 'sweep', 'window' => ['session' => 'london'], 'params' => ['tf' => '5m', 'level' => 'a']]];
        $night['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $first = app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($night, [], [], 'The saved rule')[0];
        $this->assertSame([], $first['errors']);
        // ... and "box on the Asian range, then a sweep of it in London" is the builder's one start: Level › sweep (owner 28 Dec 2026)
        $this->assertSame([['id' => 's', 'block' => 'level', 'params' => ['tf' => '5m', 'what' => 'sweep', 'items' => ['session:asia_range'], 'confirm' => 'first'], 'window' => ['session' => 'london']]], $first['ir']['setup']);
        $this->assertSame('price', \App\Livewire\Admin\StrategyBuilder::startOf($first['ir']));

        // a clock range that is no session stays a clock range (owner 28 Dec 2026: "if there is no session we can choose time")
        $clock = $night;
        $clock['setup'][0]['window'] = ['from' => '10:00', 'to' => '11:30'];
        $clock['setup'][1]['window'] = ['from' => '11:30', 'to' => '16:00'];
        $first = app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($clock, [], [], 'The saved rule')[0];
        $this->assertSame([], $first['errors']);
        $this->assertSame(['range:10:00-11:30'], $first['ir']['setup'][0]['params']['items']);
        $this->assertTrue(\App\Domain\StrategyCompiler\Blocks\MarkCatalog::valid('range:10:00-11:30', 'xau'));
        $this->assertSame('the 10:00–11:30 range', \App\Domain\StrategyCompiler\Blocks\MarkCatalog::name('range:10:00-11:30'));
        $this->assertSame('b.far', $by['Target the far side of the range instead of the near side']['ir']['target']['params']['level'] ?? null);
    }

    public function test_the_factory_verdict_shows_in_the_builder_and_a_reading_opens(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $jobs = $this->fakeJobs();
        $d = LabRuleDraft::create(['source_url' => 'https://www.youtube.com/watch?v=slXmukKAOEg', 'model' => 'builder', 'file_hash' => 'v11',
            'summary' => 'Asia', 'ir' => RuleBlocksTest::asiaSweep(), 'status' => LabDraftStatus::Pending, 'errors' => [], 'not_fitting' => [],
            'verdict' => ['result' => 'failed', 'reason' => '-388.9 R after costs, ahead of only 87.9 % of random runs', 'made_ms' => 1797600000000, 'tries' => 4,
                'best' => ['key' => 'A', 'label' => 'The saved rule'],
                'final' => ['trades' => 523, 'net_r' => -388.9, 'gross_r' => 122.3, 'buys' => 0, 'sells' => 523, 'stop_pts' => 1.87, 'cost_pts' => 0.97, 'cost_share' => 0.51,
                    'sealed' => ['net_r' => -4.6], 'second_market' => ['market_name' => 'Silver', 'net_r' => -214.0]],
                'readings' => [['key' => 'A', 'label' => 'The saved rule', 'market' => 'xau', 'trades' => 439, 'net_r' => -384.3, 'gross_r' => 100.1, 'buys' => 0, 'sells' => 439, 'random_beaten_pct' => 66.0, 'cost_share' => 0.51],
                    ['key' => 'B', 'label' => 'Both sides: step 2 watches the high and the low, so buys and sells', 'market' => 'xau', 'trades' => 664, 'net_r' => -526.4, 'gross_r' => 180.0, 'buys' => 320, 'sells' => 344, 'random_beaten_pct' => 96.7, 'cost_share' => 0.5]],
                'skipped' => [],
                // SB-4 P4: the video's example trades replayed on our data
                'fidelity' => ['examples' => 2, 'placed' => 1, 'best' => 30, 'question' => 'At 6:24 the video sells at 3756 on 2026-01-13; our reading took no trade there. What is different?',
                    'rows' => [['at' => '6:24', 'symbol' => 'GC', 'side' => 'short', 'date' => '2026-01-13', 'status' => 'placed', 'score' => 30, 'why' => 'our reading took no trade that day'],
                        ['at' => '9:41', 'symbol' => 'NQ', 'side' => 'long', 'date' => '2024-10-23', 'status' => 'skipped', 'why' => 'NQ is not a market we have data for']]]]]);

        Livewire::actingAs($owner)->test(BuilderVerdict::class, ['draftId' => $d->id])
            ->assertSee('30/100 on 1 of the video')->assertSee('not placed: NQ is not a market we have data for')
            ->assertSee('What is different?')->assertSeeHtml('watch?v=slXmukKAOEg&t=384s')
            ->assertSee('Failed')->assertSee('+122.3 R')->assertSee('Costs decide this one')->assertSee('320 / 344')
            ->call('open', 'B')->assertDispatched('builder-open-reading')
            ->call('testAgain')->assertSee('Testing');
        $this->assertSame(['kind' => 'factory', 'user' => $owner->id, 'draft_id' => $d->id, 'id' => 'j0'], $jobs->pushed[0]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->call('openReading', 'B')->assertSet('ir.setup.1.params.level', 'box')->assertSet('ir.target.params.level', 'box.far');
    }

    public function test_crypto_has_six_steps_sized_from_the_perp_library(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $cfg = \App\Domain\StrategyCompiler\Blocks\PerpRules::all();
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold EMA')->call('startBuilding')
            ->assertSet('stage', 'start')->assertSee('Step 2 of 6')->assertSee('How much')->assertDontSee('Which way?')->assertDontSee('Options &amp; VIX', false)->assertDontSee("Don't trade when")
            ->assertSet('ir.money', ['wallet' => $cfg['default_wallet'], 'size' => ['mode' => 'fixed', 'value' => $cfg['wallets']['inr']['size_default']],
                'leverage' => $cfg['leverage']['default'], 'test_wallet' => $cfg['wallets']['inr']['test_wallet_default']])
            ->call('startKind', 'ema')->assertSee('What makes the trade start? Pick one.')->assertSee('A clock time, or a session by its name')
            ->assertSee('when a 15-minute candle crosses the 20-period average line (EMA 20): up to buy, down to sell.')
            ->set('ir.setup.0.params.condition', 'above')->assertSee('when a 15-minute candle closes above the 20-period average line (EMA 20). With 1 trade a day, that is the first such close each day.')
            ->assertSee('only the candle that crosses it upward')->set('ir.setup.0.params.condition', 'cross_with_direction')
            ->call('startKind', 'time')->assertSet('ir.stop.params', StrategyBuilder::atrStop())  // a clock start has no signal candle
            ->call('toWay')->assertSet('stage', 'way')->assertSee('Buy, sell, or both?')->assertSee('A clock time has no up or down')
            ->call('setWay', 'signal')->assertSet('ir.side', 'both')  // a clock start has no signal: nothing changes
            ->call('startKind', 'ema')->call('setWay', 'long')->assertSet('ir.side', 'long')
            ->call('setWay', 'own')->assertCount('ir.ways', 2)->assertSee('▲ Buy if')->assertDontSee('India VIX')
            ->call('setWay', 'signal')->assertSet('ir.side', 'both')->assertSet('ir.direction_from', 's');
        $this->assertArrayNotHasKey('ways', $b->get('ir'));
        $this->assertSame('signal', StrategyBuilder::wayOf($b->get('ir')));

        $b->call('toSize')->assertSet('stage', 'size')->assertSee('How much goes into one trade?')->assertSee('INR wallet')->assertSee('move to liquidation')
            ->call('setSizeMode', 'pct')->assertSet('ir.money.size', ['mode' => 'pct', 'value' => $cfg['size_modes']['pct']['default']])
            ->call('setWallet', 'usdt')->assertSet('ir.money.test_wallet', $cfg['wallets']['usdt']['test_wallet_default'])->assertSet('ir.money.size.mode', 'pct')
            ->call('setLeverage', 10)->assertSet('ir.money.leverage', 10)->call('setLeverage', 7)->assertSet('ir.money.leverage', 10)
            ->set('ir.money.size.value', '2.5')->assertSet('ir.money.size.value', 2.5)
            ->call('toExits')->assertSee('Step 5 of 6')->assertSee('Stop for the day when')->assertSee('Close before funding is charged')->assertSee('being built')
            ->assertSee('Enter the trade')->set('ir.entry.params.wait_tf', '3m')->assertSee('minutes of the start; none in time = no trade')
            ->set('ir.entry.params.wait_tf', 'none')  // mtf-entry-1 (29 Dec 2026)
            ->assertSee('A candle closes against the trade')->call('toggleExit', 'candle')
            ->assertSet('ir.exit.0.block', 'candle_exit')->set('ir.exit.0.params.tf', '1h')->call('toggleExit', 'candle')  // mtf-exit-1
            ->call('toggleGuard', 'max_losses')->assertSet('ir.day_limits.max_losses', 2)
            ->assertSee('win today')->call('toggleGuard', 'max_wins')->assertSet('ir.day_limits.max_wins', 1)  // stop after a win (29 Dec 2026)
            ->assertSee('× your risk today')->assertDontSee('being built</span></span>', false)->call('toggleGuard', 'max_loss_r')->assertSet('ir.day_limits.max_loss_r', 3)
            ->call('toReview')->assertSee('no new trade after 1 winning trade that day')->assertSee('Step 6 of 6')->assertSee('Check it, then test it')->assertSee('From paper to automatic')
            ->assertSee('USDT wallet, 2.5% of the wallet at risk a trade, 10× leverage')
            ->call('goStep', 'size')->assertSet('stage', 'size')->call('goStep', 'way')->assertSet('stage', 'way');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $this->assertContains('money: leverage must be one of '.implode(', ', $cfg['leverage']['choices']),
            app(IrValidator::class)->validate(array_replace_recursive($b->get('ir'), ['money' => ['leverage' => 7]])));

        $timed = array_replace($b->get('ir'), ['setup' => [['id' => 't', 'block' => 'at_time', 'window' => ['from' => '08:00', 'to' => '23:59'],
            'params' => ['after_min' => 0, 'tf' => '15m']]], 'direction_from' => null, 'side' => 'long', 'entry' => ['block' => 'order', 'params' => ['type' => 'close']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]]]);
        $errors = app(IrValidator::class)->validate($timed);
        $said = collect(app(\App\Domain\StrategyCompiler\Blocks\IrDoctor::class)->diagnose($timed, $errors))->first(fn ($c) => str_contains((string) ($c['text'] ?? ''), 'this start has no signal candle'));
        $this->assertNotNull($said);
        $this->assertSame('Use a stop 1.5 ATR from entry', $said['fix']['label']);

        // NSE keeps its own steps: no money, guard rails on Start
        $nse = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'nse')->call('startBuilding')->call('toRule')
            ->assertSee("Don't trade when")->assertDontSee('of 6')->call('startKind', 'ema')->assertDontSee('-period average line')->call('toWay')->assertSet('stage', 'start')->call('toSize')->assertSet('stage', 'start');
        $this->assertArrayNotHasKey('money', $nse->get('ir'));
    }

    public function test_a_kept_story_is_asked_for_by_the_same_key_sentinel_writes(): void
    {
        $c = json_decode(file_get_contents(base_path('config/strategy_stages.json')), true);
        $this->assertSame("builder:story:55:1797426900000:xau:{$c['rule_engine']['version']}.{$c['trade_story']['version']}",
            \App\Domain\PublicLab\Services\BuilderJobs::storyKey(55, 1797426900000, 'xau'));
        $this->assertSame("sentinel:story:55:1797426900000:natgas:{$c['rule_engine']['version']}.{$c['trade_story']['version']}",
            \App\Domain\PublicLab\Services\BuilderJobs::paperStoryKey(55, 1797426900000, 'ng'));  // alerts/stories.py key()
    }

    public function test_backtest_numbers_turn_r_into_the_wallets_money(): void
    {
        $t = fn ($ms, $r, $e = 100.0, $st = 99.0) => ['ms' => $ms, 'r' => $r, 'entry' => $e, 'stop' => $st, 'exit' => $e + $r, 'dir' => 'long', 'net_pts' => $r - 0.01, 'ses' => 'London'];
        $day = 86_400_000;
        $trades = [$t(0, 2.0), $t($day, -1.0), $t($day + 1000, -1.0), $t(3 * $day, 2.0)];
        $money = ['wallet' => 'inr', 'size' => ['mode' => 'fixed', 'value' => 500], 'leverage' => 1, 'test_wallet' => 50000];
        $n = \App\Domain\Strategy\Support\BacktestNumbers::of($trades, ['from_ms' => 0, 'to_ms' => 365 * $day, 'random_beaten_pct' => 93,
            'sealed' => ['trades' => 3, 'net_r' => 1.5]], $money, 'xau', 'UTC');
        $this->assertSame(51000.0, $n['final']);
        $this->assertSame(1000.0, $n['net']);
        $this->assertSame(-1000.0, $n['fall']);
        $this->assertEqualsWithDelta(-100 * 1000 / 51000, $n['fall_pct'], 1e-9);
        $this->assertSame(2.0, $n['profit_factor']);
        $this->assertSame(2, $n['losing_run']);
        $this->assertSame(-1000.0, $n['worst_day']);  // two losses on day 2
        $this->assertSame(750.0, $n['sealed']['money']);
        $this->assertSame(0, $n['liquidated']);
        $this->assertGreaterThan(0, $n['margin_avg']);
        $this->assertGreaterThanOrEqual($n['margin_avg'], $n['margin_max']);
        $this->assertEqualsWithDelta(4 * 0.01 * 500, $n['costs'], 1e-9);  // 0.01 points of costs on a 1-point stop, 4 trades
        $this->assertEqualsWithDelta(1.0, $n['cost_pct'], 1e-9);
        $big = \App\Domain\Strategy\Support\BacktestNumbers::of([$t(0, 2.0, 100.0, 99.98)], [], $money, 'xau', 'UTC');
        $this->assertGreaterThanOrEqual($big['cost_warn_pct'], $big['cost_pct']);  // a 0.02-point stop: half of the risk is costs
        $page = fn ($numbers) => view('livewire.admin.partials.builder-numbers', ['numbers' => $numbers])->render();
        $this->assertStringContainsString('took ₹50 of every ₹100 put at risk', $page($big));
        $this->assertStringNotContainsString('Costs are large', $page($n));
        $this->assertSame(['London' => 1000.0], $n['sessions']);

        $pct = \App\Domain\Strategy\Support\BacktestNumbers::of([$t(0, 1.0), $t($day, 1.0)], [], ['size' => ['mode' => 'pct', 'value' => 1]] + $money, 'xau', 'UTC');
        $this->assertEqualsWithDelta(50000 * 1.01 * 1.01, $pct['final'], 1e-6);  // risk grows with the wallet

        $lev = \App\Domain\Strategy\Support\BacktestNumbers::of([$t(0, -1.0, 100.0, 50.0)], [], ['leverage' => 2] + $money, 'xau', 'UTC');
        $this->assertSame(1, $lev['liquidated']);  // a 50 % stop at 2× sits past the 45 % liquidation estimate
        $this->assertEqualsWithDelta(\App\Domain\StrategyCompiler\Blocks\PerpRules::marginOf($money['size']['value'] / 50 * 100, 2), $lev['margin_max'], 0.001);  // risk ÷ stop distance × price ÷ leverage
        $this->assertNull(\App\Domain\Strategy\Support\BacktestNumbers::of([], [], $money, 'xau', 'UTC'));
    }

    public function test_a_test_made_by_an_older_engine_can_run_once_more_and_a_red_point_lights_its_setting(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold EMA')->call('startBuilding')
            ->call('startKind', 'ema')->call('setWay', 'signal')->call('toReview')->call('saveAndTest');
        $runs = fn () => \App\Domain\Strategy\Models\StrategyTestRun::orderBy('id')->get();
        $this->assertCount(1, $runs());
        $runs()[0]->update(['status' => \App\Domain\Strategy\Enums\TestRunStatus::Done, 'result' => ['trades' => 0, 'net_r' => 0]]);  // engine 1
        $b->call('toExits')->call('toReview')->assertSee('Test again on the fixed engine')->call('saveAndTest');
        $this->assertCount(2, $runs());
        $runs()[1]->update(['status' => \App\Domain\Strategy\Enums\TestRunStatus::Done,
            'result' => ['trades' => 0, 'net_r' => 0, 'engine' => \App\Domain\Strategy\Support\RuleEngine::version(),
                'short_history' => [['tf' => '15m', 'period' => 200, 'days' => 12], ['tf' => '15m', 'period' => 20, 'days' => 2,
                    'first' => '2026-01-09', 'last' => '2026-01-10', 'from_start' => true]]]]);
        $b->call('toExits')->call('toReview')->assertDontSee('Test again on the fixed engine')
            ->assertSee('EMA 200 on 15-minute candles is used once it has seen 1,000 candles. On 12 days of this test our data did not go back that far, so no trade could start then.')
            ->assertSee('Our data for this market starts on 9 Jan 2026. The first 2 days warmed up EMA 20 on 15-minute candles (100 candles), so trades could start from 11 Jan 2026. The rest of the test ran in full.')
            ->call('saveAndTest');
        $this->assertCount(2, $runs());  // today's engine has tested it: once only, the sealed months stay unseen

        $b->call('goStep', 'exit', 'p-ir-stop-params-at')->assertSet('stage', 'exit')->assertDispatched('builder-focus', id: 'p-ir-stop-params-at')
            ->assertSeeHtml('id="p-ir-stop-params-at"');
        $b->call('goStep', 'exit', 'javascript:alert(1)')->assertNotDispatched('builder-focus', id: 'javascript:alert(1)');
    }

    public function test_crypto_result_tests_the_same_rule_on_other_markets_and_copies_a_price_point_rule(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold EMA')->call('startBuilding')
            ->call('startKind', 'ema')->call('setWay', 'signal')->call('toReview')->call('saveAndTest');
        $runs = fn () => \App\Domain\Strategy\Models\StrategyTestRun::orderBy('id')->get();
        $first = $runs()[0];
        $trade = fn ($d, $r) => ['entry_ms' => 1765770000000 + $d * 86400000, 'conf_ms' => 1765770000000 + $d * 86400000, 'exit_ms' => 1765770000000 + $d * 86400000 + 3600000,
            'side' => 'long', 'entry' => 4300, 'stop' => 4290, 'exit' => 4300 + 10 * $r, 'r' => $r, 'net_pts' => 10 * $r - 0.9, 'status' => $r > 0 ? 'win' : 'loss'];
        $done = fn ($run, $list) => $run->update(['status' => \App\Domain\Strategy\Enums\TestRunStatus::Done,
            'result' => ['trades' => count($list), 'net_r' => 1, 'engine' => \App\Domain\Strategy\Support\RuleEngine::version(), 'trade_list' => $list,
                'from_ms' => 1767897000000, 'to_ms' => 1797638400000]]);
        $done($first, [$trade(1, 2), $trade(3, -1)]);
        $b->call('toExits')->call('toReview')->assertSee('Would it have made money?')->assertSee('Try the same rule on another market')->assertSee('Gold (XAU) · this rule')
            ->assertSee('9 Jan 2026 – ')->assertDontSee('8 Jan 2026')->assertSee('the dates really tested')->assertSee('Test on Silver (XAG)')->assertSee('Test on BTC')->assertSee('Test on ETH')->assertSee('the losing ones too');

        $b->call('testOn', 'xag');
        $this->assertSame(['xau', 'xag'], $runs()->pluck('market')->all());
        $this->assertNull($runs()[1]->second_market);  // a row is its own test
        $this->assertSame($first->strategy_version_id, $runs()[1]->strategy_version_id);  // the same version: nothing copied
        $b->call('toExits')->call('toReview')->assertSee('Testing… a few minutes');
        $done($runs()[1], [$trade(2, -1), $trade(4, -1)]);
        $b->call('toExits')->call('toReview')->assertSee('−₹1,000')->assertSee('Silver (XAG): its 2 trades ›')  // its trades, each with its Story
            ->assertSee('/system/strategy-builder/story/'.$first->strategy_version_id.'/'.(1765770000000 + 4 * 86400000).'?market=xag', false);
        $b->call('testOn', 'xau')->call('testOn', 'nifty')->call('testOn', 'evil');
        $this->assertCount(2, $runs());  // its own market, other packs and unknown keys are refused

        $b->set('ir.stop.params.at', 'points')->set('ir.stop.params.points', 5)->call('toReview')->call('saveAndTest');
        $done($runs()->last(), [$trade(1, 2)]);
        $b->call('toExits')->call('toReview')->assertSee('Make a copy for Silver (XAG)')->call('testOn', 'cl')->assertHasErrors('same');
        $b->call('copyFor', 'xag')->assertSet('ir.market', 'xag')->assertSet('ir.name', 'Gold EMA · Silver (XAG)')->assertSet('stage', 'exit')
            ->assertSet('draftId', null)->assertSet('ir.stop.params.points', 5)->assertDispatched('builder-focus', id: 'p-ir-stop-params-points');
    }

    public function test_nse_and_mcx_results_offer_the_same_rule_on_their_other_instruments(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->call('choosePack', 'mcx')->call('chooseAsset', 'mcx_crude')->call('chooseTrade', 'futures')->call('chooseTf', '15m')->set('pickName', 'Crude EMA')
            ->call('startBuilding')->call('startKind', 'ema')->call('toExits')->call('toReview')->call('saveAndTest');
        $runs = fn () => \App\Domain\Strategy\Models\StrategyTestRun::orderBy('id')->get();
        $this->assertCount(1, $runs(), json_encode(app(IrValidator::class)->validate($b->get('ir'))));
        $runs()[0]->update(['status' => \App\Domain\Strategy\Enums\TestRunStatus::Done, 'result' => ['trades' => 2, 'engine' => \App\Domain\Strategy\Support\RuleEngine::version(),
            'money' => ['trades' => 2, 'wins' => 1, 'net_inr' => 1200, 'worst_drawdown_inr' => -800], 'trade_list' => []]]);
        $b->call('toExits')->call('toReview')->assertSee('Try the same rule on another instrument')->assertSee('+₹1,200')
            ->assertSee('Make a copy for Gold')->assertSee('Make a copy for Natural gas')->assertSee('choose its size');
        $b->call('testOn', 'mcx_gold')->assertHasErrors('same');
        $this->assertCount(1, $runs());  // an MCX contract size is its own commodity's: a copy, never a silent move
        $b->call('copyFor', 'mcx_gold')->assertSet('ir.market', 'mcx_gold')->assertSet('ir.name', 'Crude EMA · Gold')->assertSet('stage', 'market')
            ->assertSet('pickAsset', 'mcx_gold')->assertSet('ir.position.size', 'GOLD')->assertSet('draftId', null)->assertSet('ir.setup.0.block', 'ema');

        $n = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'nse')->call('chooseTrade', 'futures')->set('pickName', 'NIFTY EMA')
            ->call('startBuilding')->call('startKind', 'ema')->call('toExits')->call('toReview')->call('saveAndTest');
        $runs()->last()->update(['status' => \App\Domain\Strategy\Enums\TestRunStatus::Done, 'result' => ['trades' => 0, 'net_r' => 0, 'engine' => \App\Domain\Strategy\Support\RuleEngine::version()]]);
        $n->call('toExits')->call('toReview')->assertSee('Try the same rule on another instrument')->assertSee('Coming soon')
            ->assertSee('New ones show here by themselves as we add them.');
    }

    public function test_nse_shows_the_never_true_warning_and_one_sided_checks_say_they_hold_for_both_sides(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'nse')->call('startBuilding')->call('toRule')
            ->call('startKind', 'time')->call('addWay', 'long')->call('addLine', 0, 'rsi_level')->set('ir.ways.0.all.0.params.level', '52')
            ->call('addLine', 0, 'rsi_level')->set('ir.ways.0.all.1.params.side', 'below')->set('ir.ways.0.all.1.params.level', '32')
            ->assertSee('so this box never trades.')->assertSee('Make it: Buy if')
            ->call('fixClash', 0)->assertCount('ir.ways', 2)->assertSet('ir.ways.1.side', 'short')->assertDontSee('so this box never trades.');

        // draft 47 (owner 24 Dec 2026): both lines in one Trade-if / Only-if box; the fix makes a Buy-if and a Sell-if box
        foreach (['nse', 'crypto'] as $pack) {
            $c = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->set('pickName', 'RSI 52 32')->call('startBuilding');
            $pack === 'nse' ? $c->call('toRule')->call('startKind', 'time') : $c->call('startKind', 'ema');
            $pack === 'nse' ? $c->call('addWay', 'any')->call('addLine', 0, 'rsi_level', ['level' => 52])->call('addLine', 0, 'rsi_level', ['level' => 32])
                : $c->call('addOnlyIf', 'rsi_level', ['level' => 52])->call('addOnlyIf', 'rsi_level', ['level' => 32]);
            $c->set('ir.ways.0.all.0.params.tf', '1h')->set('ir.ways.0.all.1.params.tf', '1h')->set('ir.ways.0.all.1.params.side', 'below')
                ->assertSee('so this box never trades.')->assertSee('Make it: Buy if')
                ->call('fixClash', 0)->assertDontSee('so this box never trades.')->assertSet('ir.side', 'both');
            $ways = collect($c->get('ir')['ways']);
            $this->assertSame([], $ways->where('side', 'any')->all(), $pack);
            $this->assertSame([['above', 52]], $ways->where('side', 'long')->flatMap(fn ($w) => array_map(fn ($b) => [$b['params']['side'], (int) $b['params']['level']], $w['all']))->values()->all());
            $this->assertSame([['below', 32]], $ways->where('side', 'short')->flatMap(fn ($w) => array_map(fn ($b) => [$b['params']['side'], (int) $b['params']['level']], $w['all']))->values()->all());
        }

        Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold EMAs')->call('startBuilding')
            ->call('startKind', 'ema_cross')->call('addOnlyIf', 'price_vs_ema', ['period' => 200])
            ->assertSee('closed above the EMA 200, for buys and for sells alike. (To need below for sells, pick “on the trade\'s side”.)')
            ->set('ir.ways.0.all.0.params.side', 'with_direction')->assertDontSee('for buys and for sells alike');
    }

    public function test_crypto_box_with_lines_that_cannot_both_be_true_is_said_fixed_in_one_tap_and_not_saved(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold RSI')->call('startBuilding')
            ->call('startKind', 'ema')->call('toWay')->call('setWay', 'own')->assertSet('ir.ways.1.side', 'short')
            ->call('addLine', 0, 'rsi_level', ['level' => 52])->set('ir.ways.0.all.0.params.tf', '1h')->set('ir.ways.0.all.0.params.level', 52)
            ->call('addLine', 0, 'rsi_level')->set('ir.ways.0.all.1.params.tf', '1h')->set('ir.ways.0.all.1.params.side', 'below')->set('ir.ways.0.all.1.params.level', 32)
            ->assertSee('can\'t both be true at the same moment, so this box never trades.')->assertSee('Make it: Buy if');
        $this->assertCount(1, app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($b->get('ir')));
        $b->call('toReview')->assertSee('so this box never trades.')->call('saveAndTest')->assertHasErrors('review');
        $this->assertSame(0, \App\Domain\Strategy\Models\StrategyTestRun::count());

        $b->call('fixClash', 0)->assertSet('ir.ways.0.side', 'long')->assertSet('ir.ways.0.all.0.params.side', 'above')->assertCount('ir.ways.0.all', 1)
            ->assertSet('ir.ways.1.side', 'short')->assertSet('ir.ways.1.all.0.params.side', 'below')->assertSet('ir.ways.1.all.0.params.level', 32);
        $this->assertSame([], app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($b->get('ir')));

        $ok = ['block' => 'rsi_level', 'params' => ['tf' => '1h', 'period' => 14, 'side' => 'above', 'level' => 52]];
        $ir = ['tz' => 'UTC', 'ways' => [['side' => 'long', 'all' => [$ok, ['block' => 'rsi_level', 'params' => ['tf' => '1h', 'period' => 14, 'side' => 'below', 'level' => 60]]]],
            ['side' => 'any', 'all' => [$ok, ['block' => 'rsi_level', 'params' => ['tf' => '15m', 'period' => 14, 'side' => 'below', 'level' => 32]]]]]];
        $this->assertSame([], app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($ir));  // 52–60 can hold; another timeframe can too

        $res = ['trades' => 0, 'funnel' => ['days' => 250, 'starts' => 900, 'passed' => 0, 'trades' => 0, 'lines' => ['0.0' => 310, '0.1' => 0]]];
        $this->assertStringContainsString('the start happened 900 times, but “', \App\Domain\Strategy\Support\RuleEngine::noTrades($res, $ir));
        $this->assertSame('No trades: the start never happened on the 250 days tested.',
            \App\Domain\Strategy\Support\RuleEngine::noTrades(['trades' => 0, 'funnel' => ['days' => 250, 'starts' => 0]], $ir));
        $this->assertNull(\App\Domain\Strategy\Support\RuleEngine::noTrades(['trades' => 3, 'funnel' => ['starts' => 9]], $ir));
    }

    public function test_crypto_start_takes_several_emas_an_ema_cross_and_only_if_checks(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Gold EMAs')->call('startBuilding')
            ->call('startKind', 'ema_cross')->assertSet('ir.setup.0.block', 'ema_cross')->assertSet('ir.setup.0.params.fast', 9)->assertSet('ir.setup.0.params.slow', 21)
            ->assertSee('when the EMA 9 crosses the EMA 21 on 15-minute candles: up to buy, down to sell.')
            ->assertSee('Only if')->assertSee('+ Add a check')
            ->call('addOnlyIf', 'price_vs_ema', ['period' => 200, 'side' => 'evil'])->assertSet('ir.ways.0.all.0.params.period', 200)  // picked while adding
            ->assertSet('ir.ways.0.all.0.params.side', 'above')
            ->call('addOnlyIf', 'price_between_emas', ['fast' => 1, 'slow' => 150])->assertSet('ir.ways.0.all.1.params.fast', 50)->assertSet('ir.ways.0.all.1.params.slow', 150)
            ->set('ir.ways.0.all.1.params.slow', 200)->call('addOnlyIf', 'start')  // a start block is not a check
            ->assertCount('ir.ways', 1)->assertCount('ir.ways.0.all', 2)->assertSet('ir.ways.0.side', 'any')
            ->assertSee('the last closed 15-minute candle closed above the EMA 200 and the last closed 15-minute candle closed between the EMA 50 and the EMA 200, for buys and for sells alike.')->assertSee('Not all true? No trade at that start.');
        $this->assertSame('signal', StrategyBuilder::wayOf($b->get('ir')));  // the Only-if box is not "My own checks"
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));

        $b->call('toWay')->call('setWay', 'long')->assertCount('ir.ways', 1)  // one side only: the Only-if checks stay
            ->call('setWay', 'own')->assertCount('ir.ways', 3)->assertSet('ir.ways.2.side', 'any')
            ->call('setWay', 'signal')->assertCount('ir.ways', 1)
            ->call('goStep', 'start')->call('removeOnlyIf', 0)->call('removeOnlyIf', 0);
        $this->assertArrayNotHasKey('ways', $b->get('ir'));

        $bad = array_replace_recursive($b->get('ir'), ['setup' => [['params' => ['fast' => 30, 'slow' => 21]]]]);
        $this->assertContains('setup[0].params.fast: must be shorter than the slow EMA', app(IrValidator::class)->validate($bad));
    }

    public function test_a_crypto_trade_starts_by_session_name(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'Tokyo IB')->call('startBuilding')
            ->call('startKind', 'time')->assertSee('Clock time')->assertDontSee('st-session-when', false)->call('setDays', 'all')
            ->call('startSession')->assertSet('ir.setup.0.window', ['session' => 'asia'])->assertSet('ir.setup.0.params.after_min', 60)
            ->assertSet('ir.days', ['mon', 'tue', 'wed', 'thu', 'fri'])->assertDontSee('Sat only')
            ->assertSee('when the first hour (IB) of the Asian / Tokyo session is over, at 10:00 Tokyo (06:30 IST).')
            ->assertSee('which never changes: the same IST time all year')->assertDontSee('id="st-time"', false);
        $this->assertSame('time', StrategyBuilder::startOf($b->get('ir')));
        $b->call('toWay')->assertSee('A clock time has no up or down')->call('setWay', 'long')->call('goStep', 'start');
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));

        $b->call('startSession', 'london', 'open')->assertSet('ir.setup.0.params.after_min', 0)
            ->assertSee('when the London session opens, at 08:00 London (13:30 IST in winter, 12:30 IST in summer).')
            ->assertSee('so the IST time moves with its summer time');
        $b->call('startSession', 'ny_cash', 'break')->assertSet('ir.setup.0.block', 'level')->assertSet('ir.setup.0.params.items', ['session:ny_ib'])
            ->assertSet('ir.setup.0.window', ['session' => 'ny_cash'])->assertSet('ir.direction_from', 's')->set('ir.setup.0.params.tf', '5m')
            ->assertSee("when a 5-minute candle closes above the high of the first hour (IB) of the New York cash session (stocks), to buy; or closes below its low, to sell, between 10:30–16:00 New York (21:00–02:30 IST in winter, 20:00–01:30 IST in summer).")
            ->call('startSession', 'asia', 'break')->assertSet('ir.setup.0.params.tf', '5m')->set('ir.setup.0.params.tf', '1h')
            ->call('startSession', 'ny_cash', 'break')->assertSet('ir.setup.0.params.tf', '15m')  // New York's first hour ends at half past
            ->call('startSession', 'asia', 'break')->assertSet('ir.setup.0.params.items', ['session:tokyo_ib']);
        $this->assertSame('time', StrategyBuilder::startOf($b->get('ir')));
        $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')));
        $b->call('toWay')->assertDontSee('A clock time has no up or down')->call('goStep', 'start');

        $b->call('startSession', 'nope', 'sometime')->assertSet('ir.setup.0.block', 'level')  // unknown words change nothing
            ->call('startKind', 'time')->assertSet('ir.setup.0.window.from', '08:00')->assertSee('id="st-time"', false);
        $level = array_replace($b->get('ir'), ['setup' => [['id' => 's', 'block' => 'level', 'window' => ['from' => '00:00', 'to' => '23:59'], 'params' => ['tf' => '15m', 'what' => 'break', 'items' => ['session:tokyo_ib']]]]]);
        $this->assertSame('price', StrategyBuilder::startOf($level));  // the Level card's own rule stays a Level start
    }

    public function test_the_session_card_offers_every_session_of_the_catalog(): void
    {
        $C = \App\Domain\MarketData\Sessions\SessionCatalog::class;
        $owner = User::factory()->create(['is_super_admin' => true]);
        $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', 'crypto')->set('pickName', 'All sessions')->call('startBuilding')->call('startSession');
        $html = $b->html();
        foreach (['crypto' => 'xau', 'nse' => 'nifty', 'mcx' => 'mcx_crude'] as $market) {
            $want = array_values(array_map(fn ($w) => [$w['id'], $w['name']], array_filter($C::namedWindows($market), fn ($w) => ! isset($w['minutes']))));
            $this->assertSame($want, array_map(fn ($s) => [$s['id'], $s['name']], $C::sessionStarts($market)));
        }
        foreach ($C::sessionStarts('xau') as $s) {
            $this->assertStringContainsString('data-session="'.$s['id'].'"', $html);
            $this->assertStringContainsString(e($s['name']), $html);
            foreach ($C::sessionWhens($s) as $when) {  // each start is a valid rule that reads back as itself
                $b->call('startSession', $s['id'], $when);
                $this->assertSame([$s['id'], $when], [StrategyBuilder::sessionOf($b->get('ir'))['session']['id'] ?? null, StrategyBuilder::sessionOf($b->get('ir'))['when'] ?? null]);
                $this->assertSame([], array_diff(app(IrValidator::class)->validate($b->get('ir')), ["direction_from: is required when side is 'both'"]), $s['id'].' '.$when);  // buy or sell comes on the next step
            }
        }
        $b->call('startSession', 'asia', 'over')->assertSee('when the Asian / Tokyo session is over, at 18:00 Tokyo (14:30 IST).')
            ->call('startSession', 'asia', 'range')->assertSet('ir.setup.0.window', ['session' => 'asia', 'part' => 'after'])->assertSet('ir.setup.0.params.items', ['session:asia'])
            ->assertSee('is over, at 18:00 Tokyo (14:30 IST), and a 15-minute candle closes above its high, to buy; or closes below its low, to sell, until the trading day ends.')
            ->call('startSession', 'newyork', 'range')->assertSet('ir.setup.0.params.items', ['session:newyork_ib'])->assertDontSee('when it is over and price')
            ->call('startSession', 'pre_tokyo', 'break')->assertSet('ir.setup.0.params.items', ['session:pre_tokyo'])->assertSee('18:00 New York–09:00 Tokyo')
            ->call('startSession', 'ldn_ny', 'over')->assertSee('when the London–New York overlap is over, at 17:00 London');
        foreach (['newyork' => 'after', 'asia' => 'before', 'tokyo_ib' => 'after'] as $id => $part) {
            $bad = array_replace($b->get('ir'), ['setup' => [['id' => 's', 'block' => 'at_time', 'window' => ['session' => $id, 'part' => $part], 'params' => ['after_min' => 0, 'tf' => '15m']]]]);
            $this->assertStringContainsString('setup[0].window.part: can only be', implode(' ', app(IrValidator::class)->validate($bad)));
        }
    }

    public function test_nse_and_mcx_start_after_their_opening_hour_or_on_its_break(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        foreach ([['nse', 'nifty', 'nse_day', 'nse_ib', 'NSE trading day', '10:15', '09:15'], ['mcx', 'mcx_crude', 'mcx_session', 'mcx_ib', 'MCX trading day', '10:00', '09:00']] as [$pack, $market, $day, $ib, $name, $end, $open]) {
            $b = Livewire::actingAs($owner)->test(StrategyBuilder::class)->call('choosePack', $pack)->call('chooseAsset', $market)->call('chooseTrade', 'futures')
                ->set('pickName', 'IB '.$name)->call('startBuilding')->call('startKind', 'time')->set('ir.side', 'long')
                ->call('startSession')->assertSet('ir.setup.0.window', ['session' => $day])->assertSet('ir.setup.0.params.after_min', 60)->assertSet('ir.side', 'long')
                ->assertSee("the first hour (IB) of the {$name} is over, at {$end} IST")->assertSee('id="st-side"', false)->assertDontSee('summer time')->assertDontSee('Parts of the day')->assertDontSee('when it is over');
            $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')), $name);
            $b->call('startSession', $day, 'open')->assertSee("the {$name} opens, at {$open} IST")
                ->call('startSession', $day, 'break')->assertSet('ir.side', 'both')->assertSet('ir.setup.0.params.items', ['session:'.$ib])
                ->assertSee("closes below its low, to sell, from {$end} IST until the market closes")->assertDontSee('id="st-side"', false)
                ->set('ir.setup.0.params.tf', '1h')->call('startSession', $day, 'break')->assertSet('ir.setup.0.params.tf', '1h');
            $this->assertSame([], app(IrValidator::class)->validate($b->get('ir')), $name);
            if ($pack === 'mcx') {  // the step headers say what is traded
                $b->assertSee('Crude oil futures')->assertDontSee('Crude oil options')->call('toExits')->assertSee('Crude oil futures')
                    ->call('toReview')->assertSee('Crude oil futures')->assertDontSee('Crude oil options')->call('goStep', 'start');
            }
            $b->call('startSession', $day, 'range')->assertSet('ir.setup.0.window', ['session' => $day])->assertSet('ir.setup.0.params.items', ['session:'.$ib]);  // the market is shut then
            $b->call('startSession', 'asia', 'after')->assertSet('ir.setup.0.window', ['session' => $day]);  // only its own market's sessions
        }
    }

    /** Owner 28 Dec 2026: "A trade can run intraday, some day, weekly, monthly … true in all market". */
    public function test_a_trade_can_stay_open_for_days_weeks_or_months(): void
    {
        $c = $this->exitStep('short_straddle');
        $ir = $c->get('ir');
        $ir['exit'] = [];
        $c->set('ir', $ir)->assertSee('Otherwise hold to expiry.')->assertDontSee('so a trade closes after 3 days')
            ->set('ir.exit', [['block' => 'signal_flip', 'params' => []]])->assertSee('so a trade closes after 3 days at the latest')->set('ir.exit', [])->call('toggleExit', 'held')
            ->call('openFor', '10', 'day')->assertSet('ir.exit.0.params.minutes', 14400)->assertSee('it has been open for 10 days')->assertSee('One trade at a time')
            ->call('openFor', '2', 'month')->assertSet('ir.exit.0.params.minutes', 86400)->assertSee('it has been open for 2 months')
            ->call('openFor', '99', 'month')->assertSet('ir.exit.0.params.minutes', 259200)
            ->call('openFor', '', 'day')->call('openFor', '-4', 'day')->assertSet('ir.exit.0.params.minutes', 259200);
        $this->assertSame([], array_filter(app(\App\Domain\StrategyCompiler\Blocks\IrValidator::class)->validate($c->get('ir')), fn ($e) => str_contains(json_encode($e), 'time_in_trade')));
    }
}
