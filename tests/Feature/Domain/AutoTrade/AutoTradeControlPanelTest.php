<?php

namespace Tests\Feature\Domain\AutoTrade;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Models\AutoTradeSetting;
use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use App\Domain\AutoTrade\Services\AutoTradeSettings;
use App\Domain\AutoTrade\Support\AutoTradeChangeRefused;
use App\Domain\AutoTrade\Support\AutoTradeChangeText;
use App\Domain\AutoTrade\Support\RuleCatalog;
use App\Domain\AutoTrade\Support\SentinelStrategyCatalog;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\PaperRecord;
use App\Livewire\AutoTrade\AutoTradePanel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** Auto trade control panel (docs/AiBot/TradeGenomeSentinel/98_AUTO_TRADE_CONTROL_PANEL.md). */
class AutoTradeControlPanelTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    private User $user;

    private AutoTradeChangeService $changes;

    private AutoTradeSettings $settings;

    private string $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = tempnam(sys_get_temp_dir(), 'reg');
        file_put_contents($this->registry, json_encode([
            'markets' => [['key' => 'xau', 'label' => 'Gold'], ['key' => 'xag', 'label' => 'Silver'], ['key' => 'cl', 'label' => 'Crude']],
            'strategies' => [
                ['id' => 'ema-buy-15m', 'name' => 'EMA buy 15M', 'timeframe' => '15M', 'entry' => 'market',
                    'markets' => ['xau' => ['status' => 'live'], 'xag' => ['status' => 'live'], 'cl' => ['status' => 'not tested']]],
                ['id' => 'ema5-snapback', 'name' => 'EMA5 snap-back', 'entry' => 'market', 'markets' => ['xau' => ['status' => 'live']]],
                ['id' => 'ng-fvg-choch', 'name' => 'FVG after CHoCH', 'entry' => 'limit', 'markets' => ['cl' => ['status' => 'live']]],
                ['id' => 'old', 'name' => 'Old', 'status' => 'retired', 'entry' => 'market', 'markets' => ['xau' => ['status' => 'live']]],
            ],
        ]));
        config(['sentinel.registry_path' => $this->registry, 'sentinel.journal.key' => self::KEY]);
        $this->user = User::factory()->create(['password' => Hash::make('secret-pw')]);
        config(['sentinel.journal.user_id' => $this->user->id]);
        $this->changes = app(AutoTradeChangeService::class);
        $this->settings = app(AutoTradeSettings::class);
    }

    protected function tearDown(): void
    {
        @unlink($this->registry);
        parent::tearDown();
    }

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    public function test_defaults_and_strategies_come_from_the_catalog_and_the_registry(): void
    {
        $e = $this->settings->effective($this->user->id);

        $this->assertSame('off', $e['account']['master']);
        $this->assertSame('next_0600', $e['account']['change_wait']);
        $this->assertSame('0.5', $e['default']['risk_pct']);
        $this->assertSame(['ema-buy-15m', 'ema5-snapback', 'ng-fvg-choch'], array_keys($e['strategies']), 'retired strategies are left out');
        $this->assertSame('off', $e['strategies']['ema-buy-15m']['modes']['xag']['USDT']);
        $this->assertArrayNotHasKey('cl', $e['strategies']['ema-buy-15m']['markets'], 'a market that is not live is not listed');
        $this->assertFalse($e['strategies']['ema-buy-15m']['rules']['risk_pct']['own']);
    }

    public function test_a_safer_change_works_at_once(): void
    {
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.25', 'news_min' => '45'], now: $this->at('2026-11-26 10:00'));

        $this->assertCount(2, $r['applied']);
        $this->assertSame([], $r['pending']);
        $this->assertSame('0.25', $this->settings->effective($this->user->id)['default']['risk_pct']);
    }

    public function test_a_riskier_change_waits_until_the_next_0600_ist_and_then_applies(): void
    {
        // 10:00 UTC = 15:30 IST → next 06:00 IST = 00:30 UTC next day
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.75'], now: $this->at('2026-11-26 10:00'));

        $this->assertSame([], $r['applied']);
        $this->assertSame('2026-11-27 00:30:00', $r['pending'][0]->effective_at->format('Y-m-d H:i:s'));
        $this->assertSame('0.5', $this->settings->effective($this->user->id)['default']['risk_pct']);

        $this->assertSame(0, $this->changes->applyDue($this->at('2026-11-27 00:29')));
        $this->assertSame(1, $this->changes->applyDue($this->at('2026-11-27 00:30')));
        $this->assertSame('0.75', $this->settings->effective($this->user->id)['default']['risk_pct']);
    }

    public function test_before_0600_ist_the_wait_ends_the_same_morning(): void
    {
        // 23:00 UTC = 04:30 IST → 06:00 IST the same IST day = 00:30 UTC
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $this->at('2026-11-26 23:00'));

        $this->assertSame('2026-11-27 00:30:00', $r['pending'][0]->effective_at->format('Y-m-d H:i:s'));
    }

    public function test_dry_sends_nothing_so_off_and_dry_switch_at_once_and_only_live_waits(): void
    {
        $now = $this->at('2026-11-30 07:00');  // 12:30 IST
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry'], now: $now);
        $this->assertCount(1, $r['applied']);
        $this->assertSame('neutral', $r['applied'][0]->direction);
        $this->assertSame('dry', $this->settings->effective($this->user->id)['account']['master']);

        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $now);
        $this->assertCount(1, $r['pending'], 'DRY to LIVE is riskier and waits');
        $this->assertSame('2026-12-01 00:30:00', $r['pending'][0]->effective_at->format('Y-m-d H:i:s'));

        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'off'], now: $now);
        $this->assertCount(1, $r['applied'], 'back to OFF at once, and it replaces the waiting LIVE');
        $this->assertSame(0, $this->changes->applyDue($this->at('2026-12-01 00:30')));
        $this->assertSame('off', $this->settings->effective($this->user->id)['account']['master']);

        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $now);
        $this->changes->applyDue($this->at('2026-12-01 00:30'));
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry'], now: $this->at('2026-12-01 01:00'));
        $this->assertSame('safer', $r['applied'][0]->direction, 'LIVE to DRY is safer, at once');
    }

    public function test_shortening_the_wait_is_itself_riskier_and_waits(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['change_wait' => 'now'], now: $now);
        $this->assertCount(1, $r['pending']);

        $this->changes->applyDue($this->at('2026-11-27 00:30'));
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.75'], now: $this->at('2026-11-27 01:00'));
        $this->assertCount(1, $r['applied'], 'with the wait at "at once" a riskier change works at once');
    }

    public function test_cancel_keeps_the_setting_in_force_and_a_new_change_replaces_a_waiting_one(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $first = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.75'], now: $now)['pending'][0];
        $second = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '1'], now: $now)['pending'][0];

        $this->assertSame(AutoTradeChange::REPLACED, $first->fresh()->status);
        $this->assertTrue($this->changes->cancel($this->user->id, $second->id));
        $this->assertSame(0, $this->changes->applyDue($this->at('2026-11-28 00:00')));
        $this->assertSame('0.5', $this->settings->effective($this->user->id)['default']['risk_pct']);
    }

    public function test_a_strategy_follows_default_until_it_has_its_own_rule_and_can_go_back(): void
    {
        $scope = RuleCatalog::strategyScope('ema-buy-15m');
        $now = $this->at('2026-11-26 10:00');

        $this->changes->request($this->user->id, $scope, ['news_min' => '60', 'trail' => 'c'], now: $now);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['news_min' => '45', 'target_r' => '3'], now: $now);
        $rules = $this->settings->effective($this->user->id)['strategies']['ema-buy-15m']['rules'];
        $this->assertSame(['value' => '60', 'own' => true], $rules['news_min'], 'its own rule is kept');
        $this->assertSame(['value' => '3', 'own' => false], $rules['target_r'], 'other rules follow Default');
        $this->assertSame('45', $this->settings->effective($this->user->id)['strategies']['ema5-snapback']['rules']['news_min']['value']);

        // back to Default: 60 → 45 min around news is riskier, so it waits
        $r = $this->changes->request($this->user->id, $scope, [], ['news_min', 'trail'], now: $now);
        $this->assertCount(1, $r['applied'], 'trail C → B is neutral');
        $this->assertCount(1, $r['pending']);
        $this->changes->applyDue($this->at('2026-11-27 00:30'));
        $rules = $this->settings->effective($this->user->id)['strategies']['ema-buy-15m']['rules'];
        $this->assertSame(['value' => '45', 'own' => false], $rules['news_min']);
    }

    public function test_ceilings_account_limits_and_locked_modes_are_refused_and_nothing_is_saved(): void
    {
        $now = $this->at('2026-11-26 10:00');
        foreach ([
            [RuleCatalog::SCOPE_ACCOUNT, ['max_risk_pct' => '3']],                       // ceiling 2
            [RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '1.5']],                         // your limit 1
            [RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => 'abc']],
            [RuleCatalog::SCOPE_MODE, ['ema-buy-15m|xau|USDT' => 'auto']],              // locked
            [RuleCatalog::SCOPE_MODE, ['ema5-snapback|xag|USDT' => 'one_click']],       // not a market of that strategy
            [RuleCatalog::SCOPE_MODE, ['ema-buy-15m|xau|USDT' => 'paper']],             // removed mode
            [RuleCatalog::SCOPE_MODE, ['ema-buy-15m|xag|USDT' => 'auto']],              // Auto is locked
            [RuleCatalog::strategyScope('nope'), ['risk_pct' => '0.5']],
        ] as [$scope, $values]) {
            try {
                $this->changes->request($this->user->id, $scope, $values, now: $now);
                $this->fail('refused expected for '.json_encode($values));
            } catch (AutoTradeChangeRefused) {
            }
        }
        $this->assertSame(0, AutoTradeChange::query()->count());
    }

    public function test_a_strategy_switches_on_at_once_while_nothing_can_be_sent_and_waits_once_live(): void
    {
        $cell = 'ema-buy-15m|xau|USDT';
        $now = $this->at('2026-11-26 10:00');
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'one_click'], now: $now);
        $this->assertCount(1, $r['applied'], 'master OFF: on at once');
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'off'], now: $now);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry'], now: $now);
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'one_click'], now: $now);
        $this->assertCount(1, $r['applied'], 'master DRY: on at once');
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'off'], now: $now);

        $live = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $now);
        $this->assertCount(1, $live['pending'], 'LIVE always waits');
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'one_click'], now: $now);
        $this->assertSame($cell, $r['pending'][0]->key, 'LIVE waiting: switching on waits too');

        $this->changes->applyDue($this->at('2026-11-27 00:30'));
        $this->assertSame('live', $this->settings->effective($this->user->id)['account']['master']);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'off'], now: $this->at('2026-11-27 01:00'));
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'one_click'], now: $this->at('2026-11-27 01:00'));
        $this->assertCount(1, $r['pending'], 'LIVE in force: switching on waits');
        $this->changes->applyDue($this->at('2026-11-28 00:30'));
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$cell => 'off'], now: $this->at('2026-11-28 01:00'));
        $this->assertCount(1, $r['applied'], 'switching off is always at once');
    }

    public function test_running_the_trade_says_it_is_not_used_automation_runs_as_tested(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class, ['tab' => 'default'])
            ->assertSee('Running the trade')->assertSee('Not used. An automated strategy runs exactly as tested')
            ->assertSee('Not used: automation runs as tested');
    }

    public function test_the_lease_is_held_only_by_the_machine_the_command_named(): void
    {
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 't40'])->assertStatus(401);
        $h = ['X-Sentinel-Key' => self::KEY];
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 't40'], $h)->assertOk()
            ->assertJson(['held' => false, 'holder' => null]);  // no row: nobody may send
        $this->artisan('auto-trade:lease', ['host' => 't40'])->assertSuccessful();
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 't40'], $h)->assertOk()->assertJson(['held' => true, 'holder' => 't40']);
        $this->assertNotNull(DB::table('auto_trade_lease')->value('heartbeat_at'));
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 'home-pc'], $h)->assertOk()
            ->assertJson(['held' => false, 'holder' => 't40']);  // asking never takes it over
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 'bad host!'], $h)->assertStatus(422);
        $this->artisan('auto-trade:lease', ['host' => 'home-pc'])->expectsOutputToContain('was t40')->assertSuccessful();
        $this->postJson('/internal/sentinel/auto-trade/lease', ['host' => 't40'], $h)->assertJson(['held' => false, 'holder' => 'home-pc']);
    }

    public function test_a_limit_entry_strategy_can_be_switched_on(): void
    {
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_MODE, ['ng-fvg-choch|cl|INR' => 'one_click'], now: $this->at('2026-11-30 08:00'));
        $this->assertCount(1, $r['applied'], 'FVG (a resting limit) can be automated since 30 Nov');
        $this->assertNull(app(SentinelStrategyCatalog::class)->whyNotAutomatable('ng-fvg-choch', 'cl', 'USDT'));
    }

    public function test_the_log_is_hash_chained(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.25'], now: $now);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['news_min' => '60'], now: $now);
        [$a, $b] = AutoTradeChange::query()->orderBy('id')->get()->all();

        $this->assertNull($a->prev_hash);
        $this->assertSame($a->hash, $b->prev_hash);
        $this->assertSame(64, strlen($b->hash));
    }

    public function test_the_limits_tab_turns_dry_on_at_once_with_the_password(): void
    {
        $this->actingAs($this->user);
        Livewire::withQueryParams(['tab' => 'limits'])->test(AutoTradePanel::class)
            ->set('form.master', 'dry')
            ->assertSee('DRY (logs; only your ▶ Place with PIN sends)')
            ->call('askSave', 'limits')
            ->set('password', 'secret-pw')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Auto trading is in DRY RUN');
        $this->assertSame('dry', $this->settings->effective($this->user->id)['account']['master']);
    }

    public function test_start_dry_run_is_one_tap_works_at_once_and_not_while_stopped_on_the_t40(): void
    {
        $dir = sys_get_temp_dir().'/at-dry-'.uniqid();
        mkdir($dir);
        config(['sentinel.auto_root' => $dir]);
        $this->actingAs($this->user);

        file_put_contents($dir.'/STOP', json_encode(['by' => 'telegram']));
        Livewire::test(AutoTradePanel::class)->call('startDry')->assertSee('Not started: the kill switch is on');
        $this->assertSame('off', $this->settings->effective($this->user->id)['account']['master']);

        unlink($dir.'/STOP');
        Livewire::test(AutoTradePanel::class)->assertSeeHtml('wire:click="startDry"')->call('startDry')
            ->assertSee('Auto trading is in DRY RUN')->assertDontSeeHtml('wire:click="startDry"');
        $this->assertSame('dry', $this->settings->effective($this->user->id)['account']['master']);
        $this->assertSame(0, AutoTradeChange::query()->where('status', AutoTradeChange::PENDING)->count());

        rmdir($dir);
    }

    public function test_the_page_saves_only_with_the_right_password(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class)
            ->call('show', 'default')
            ->set('form.risk_pct', '0.25')
            ->call('askSave', 'default')
            ->set('password', 'wrong')
            ->call('save')
            ->assertHasErrors('password');
        $this->assertSame(0, AutoTradeChange::query()->count());

        Livewire::test(AutoTradePanel::class)
            ->call('show', 'default')
            ->set('form.risk_pct', '0.25')
            ->set('form.news_min', '15')
            ->call('askSave', 'default')
            ->set('password', 'secret-pw')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('In force now')
            ->assertSee('takes effect');
        $this->assertSame('0.25', $this->settings->effective($this->user->id)['default']['risk_pct']);
        $this->assertSame(1, AutoTradeChange::query()->where('status', 'pending')->count());
    }

    public function test_the_page_sets_a_strategy_rule_and_a_mode(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class)
            ->call('show', 'strategy', 'ema-buy-15m')
            ->set('useDefault.target_r', false)
            ->set('form.target_r', '1.5')
            ->call('askSave', 'strategy')
            ->set('password', 'secret-pw')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['value' => '1.5', 'own' => true],
            $this->settings->effective($this->user->id)['strategies']['ema-buy-15m']['rules']['target_r']);

        Livewire::test(AutoTradePanel::class)
            ->call('show', 'strategies')
            ->set('modes.ema-buy-15m.xau.USDT', 'one_click')
            ->call('askSave', 'modes')
            ->set('password', 'secret-pw')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('one_click', AutoTradeChange::query()->where('key', 'ema-buy-15m|xau|USDT')->where('status', 'applied')->value('new_value'),
            'master OFF: switching on works at once');
        $this->assertSame('one_click', $this->settings->effective($this->user->id)['strategies']['ema-buy-15m']['modes']['xau']['USDT']);

        foreach (['overview', 'limits', 'history'] as $tab) {
            Livewire::test(AutoTradePanel::class)->call('show', $tab)->assertOk();
        }
        $this->get('/admin/auto-trade')->assertOk()->assertSee('Auto trade');
    }

    public function test_sentinel_reads_the_settings_in_force_with_its_key(): void
    {
        $this->getJson('/internal/sentinel/auto-trade/settings')->assertStatus(401);

        $json = $this->getJson('/internal/sentinel/auto-trade/settings', ['X-Sentinel-Key' => self::KEY])->assertOk()->json();
        $this->assertSame('off', $json['account']['master']);
        $this->assertSame('0.5', $json['strategies']['ema-buy-15m']['rules']['risk_pct']);
        $this->assertSame(['auto'], $json['locked_modes']);
        $this->assertSame('market', $json['strategies']['ema-buy-15m']['entry']);
        $this->assertSame(64, strlen($json['hash']));
    }

    public function test_sentinel_lists_the_riskier_changes_that_waited_one_batch_per_save(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.75', 'max_trades_day' => '5'], now: $now);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.25'], now: $this->at('2026-11-26 10:05'));
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $this->at('2026-11-26 10:06'));
        CarbonImmutable::setTestNow($this->at('2026-11-26 11:00'));

        $this->getJson('/internal/sentinel/auto-trade/changes')->assertStatus(401);
        $rows = $this->getJson('/internal/sentinel/auto-trade/changes', ['X-Sentinel-Key' => self::KEY])->assertOk()->json('changes');

        // the safer 0.25 applied at once (not listed) and replaced the waiting 0.75; the trades-a-day and master wait
        $this->assertSame(['replaced', 'pending', 'pending'], array_column($rows, 'status'));
        $this->assertSame('Default · Risk per trade: 0.5 % of wallet → 0.75 % of wallet', $rows[0]['text']);
        $this->assertSame($rows[0]['batch'], $rows[1]['batch'], 'one save = one batch');
        $this->assertNotSame($rows[1]['batch'], $rows[2]['batch']);
        $this->assertSame('2026-11-27T00:30:00Z', $rows[2]['effective_at']);
        CarbonImmutable::setTestNow();
    }

    public function test_undo_from_telegram_cancels_only_waiting_changes_and_says_where(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $wait = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '0.75'], now: $now)['pending'][0];
        $done = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['max_trades_day' => '1'], now: $now)['applied'][0];

        $this->postJson('/internal/sentinel/auto-trade/changes/cancel', ['ids' => [$wait->id]])->assertStatus(401);
        $this->postJson('/internal/sentinel/auto-trade/changes/cancel', ['ids' => [$wait->id, $done->id, 999]],
            ['X-Sentinel-Key' => self::KEY])->assertOk()->assertExactJson(['cancelled' => [$wait->id]]);

        $this->assertSame(AutoTradeChange::CANCELLED, $wait->fresh()->status);
        $this->assertSame('cancelled from telegram', $wait->fresh()->note);
        $this->assertSame(AutoTradeChange::APPLIED, $done->fresh()->status, 'an applied change is never undone this way');
        $this->assertSame(0, $this->changes->applyDue($this->at('2026-11-28 00:00')));
        $this->assertSame('0.5', $this->settings->effective($this->user->id)['default']['risk_pct']);
    }

    public function test_entry_order_is_market_by_default_and_market_is_the_riskier_choice(): void
    {
        $this->assertSame('market', $this->settings->effective($this->user->id)['default']['entry_order']);
        $now = $this->at('2026-11-26 10:00');
        $safer = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['entry_order' => 'ioc_limit'], now: $now);
        $this->assertCount(1, $safer['applied'], 'to the capped limit = safer, at once');
        $riskier = $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['entry_order' => 'market'], now: $now);
        $this->assertCount(1, $riskier['pending'], 'back to market = riskier, waits');
    }

    public function test_stop_turns_master_off_at_once_and_cancels_every_waiting_change(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['change_wait' => 'now'], now: $now);
        $this->changes->applyDue($this->at('2026-11-27 00:30'));  // riskier changes now apply at once
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry'], now: $this->at('2026-11-27 01:00'));
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['change_wait' => 'next_0600'], now: $this->at('2026-11-27 01:00'));
        $this->assertSame('dry', $this->settings->effective($this->user->id)['account']['master']);
        // a riskier change that waits (from a wait of next 06:00 again)
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_DEFAULT, ['risk_pct' => '1'], now: $this->at('2026-11-27 01:01'));

        $this->postJson('/internal/sentinel/auto-trade/stop')->assertStatus(401);
        $this->postJson('/internal/sentinel/auto-trade/stop', [], ['X-Sentinel-Key' => self::KEY])
            ->assertOk()->assertExactJson(['cancelled' => 1, 'master_was' => 'dry']);

        $this->assertSame('off', $this->settings->effective($this->user->id)['account']['master']);
        $this->assertSame(0, AutoTradeChange::query()->where('status', AutoTradeChange::PENDING)->count());
        $this->assertSame('cancelled by STOP from telegram',
            AutoTradeChange::query()->where('key', 'risk_pct')->value('note'));
        $this->assertSame(0, $this->changes->applyDue($this->at('2026-11-30 00:00')), 'nothing left to take effect');
    }

    public function test_the_page_stops_with_one_tap_and_no_password(): void
    {
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'live'], now: $this->at('2026-11-26 10:00'));
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class)->assertSee('Cancel waiting changes')->call('stopNow')->assertHasNoErrors();

        $this->assertSame(0, AutoTradeChange::query()->where('status', AutoTradeChange::PENDING)->count());
        $this->assertSame('off', $this->settings->effective($this->user->id)['account']['master']);
    }

    public function test_overview_shows_every_way_to_stop_how_to_start_and_a_stop_on_the_t40(): void
    {
        $dir = sys_get_temp_dir().'/auto-'.uniqid();
        mkdir($dir);
        config(['sentinel.auto_root' => $dir]);
        file_put_contents($dir.'/status.json', json_encode(['master' => 'off']));
        $this->actingAs($this->user);

        Livewire::test(AutoTradePanel::class)
            ->assertSee('Stop at once (no password, no PIN)')
            ->assertSee('/stop')
            ->assertSee('python -m bots.tradegenome_sentinel.auto stop')
            ->assertSee('takes effect at the next 06:00 IST')
            ->assertSee('Auto trading is OFF')
            ->assertDontSeeHtml('wire:click="stopNow"')
            ->assertSee('None. Automation is off for every strategy.')
            ->assertSee('Only a ▶ Place you approve with your PIN', false)
            ->assertDontSee('auto start');

        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['change_wait' => 'now'], now: $this->at('2026-11-26 10:00'));
        $this->changes->applyDue($this->at('2026-11-27 00:30'));
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry']);
        Livewire::test(AutoTradePanel::class)
            ->assertSee('Auto trading is in DRY RUN')
            ->assertSeeHtml('wire:click="stopNow"')
            ->assertSee('None', false)
            ->assertDontSee('not answering');  // status.json was just written: the job counts as alive
        touch($dir.'/status.json', time() - 600);
        Livewire::test(AutoTradePanel::class)->assertSee('The Sentinel auto job is not answering (last seen 10 min ago)');

        file_put_contents($dir.'/STOP', json_encode(['by' => 'telegram', 'at' => '2026-11-27T09:30:00+00:00']));
        Livewire::test(AutoTradePanel::class)
            ->assertSee('Auto trading is STOPPED')
            ->assertSee('The kill switch is on (by telegram)')
            ->assertSee('python -m bots.tradegenome_sentinel.auto start');

        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    public function test_strategies_tab_switch_shows_why_a_cell_cannot_be_automated(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class, ['tab' => 'strategies'])
            ->assertSee('Automate a strategy')
            ->assertDontSee('Paper')
            ->assertDontSee('limit-order entries need their own design')
            ->assertDontSee('no max quantity for Silver')
            ->call('toggleAutomate', 'ema-buy-15m', 'xau', 'USDT')
            ->assertSet('modes.ema-buy-15m.xau.USDT', 'one_click')
            ->assertSee('Automated · One-click')
            ->call('toggleAutomate', 'ema-buy-15m', 'xau', 'USDT')
            ->assertSet('modes.ema-buy-15m.xau.USDT', 'off');
    }

    public function test_the_migration_turns_removed_modes_into_off_and_history_keeps_their_names(): void
    {
        foreach (['ema-buy-15m|xau|INR' => 'paper', 'ema-buy-15m|xau|USDT' => 'alert', 'ema5-snapback|xau|USDT' => 'one_click'] as $k => $v) {
            AutoTradeSetting::query()->create(['user_id' => $this->user->id, 'scope' => 'mode', 'key' => $k, 'value' => $v]);
        }
        (require database_path('migrations/2026_11_27_100000_auto_trade_modes_off_one_click_auto.php'))->up();

        $m = $this->settings->effective($this->user->id)['strategies'];
        $this->assertSame(['off', 'off'], [$m['ema-buy-15m']['modes']['xau']['INR'], $m['ema-buy-15m']['modes']['xau']['USDT']]);
        $this->assertSame('one_click', $m['ema5-snapback']['modes']['xau']['USDT']);
        $this->assertSame('Paper (old)', app(AutoTradeChangeText::class)->value('mode', 'ema-buy-15m|xau|INR', 'paper'));
    }

    public function test_a_cell_inherits_from_the_strategy_and_default_and_can_have_its_own_rules_and_size(): void
    {
        $now = $this->at('2026-11-26 10:00');
        $this->changes->request($this->user->id, RuleCatalog::strategyScope('ema5-snapback'), ['news_min' => '45'], now: $now);
        $cell = RuleCatalog::cellScope('ema5-snapback', 'xau', 'INR');
        $r = $this->changes->request($this->user->id, $cell, ['size_method' => 'fixed_capped', 'size_qty' => '0.25', 'risk_by' => 'money',
            'risk_money' => '2000', 'chase_r' => '0.2'], now: $now);
        $this->changes->applyDue($this->at('2026-11-27 00:30'));

        $c = $this->settings->effective($this->user->id)['strategies']['ema5-snapback']['cells']['xau'];
        $this->assertSame(['45', 'strategy'], [$c['INR']['news_min']['value'], $c['INR']['news_min']['from']]);
        $this->assertSame(['0.2', 'cell'], [$c['INR']['chase_r']['value'], $c['INR']['chase_r']['from']]);
        $this->assertSame(['0.25', 'fixed_capped'], [$c['INR']['size_qty']['value'], $c['INR']['size_method']['value']]);
        $this->assertSame(['0.3', 'default'], [$c['USDT']['chase_r']['value'], $c['USDT']['chase_r']['from']], 'the other wallet is untouched');
        $this->assertSame('risk', $c['USDT']['size_method']['value'], 'no size set = risk-based');

        $json = $this->getJson('/internal/sentinel/auto-trade/settings', ['X-Sentinel-Key' => self::KEY])->json();
        $this->assertSame('2000', $json['strategies']['ema5-snapback']['cells']['xau']['INR']['risk_money']);
        $this->assertSame(['INR' => '0.25', 'USDT' => '0.05'], $json['qty_ceiling']['xau']);

        // back to inherit
        $this->changes->request($this->user->id, $cell, [], ['chase_r'], now: $this->at('2026-11-27 01:00'));
        $this->changes->applyDue($this->at('2026-11-28 00:30'));
        $this->assertSame('default', $this->settings->effective($this->user->id)['strategies']['ema5-snapback']['cells']['xau']['INR']['chase_r']['from']);
        $this->assertSame('Fixed, reduced when the SL is far', app(AutoTradeChangeText::class)->value($cell, 'size_method', 'fixed_capped'));
        $this->assertStringStartsWith('EMA5 snap-back · Gold · INR · ', app(AutoTradeChangeText::class)->label($cell, 'size_qty'));
    }

    public function test_a_cell_quantity_above_its_max_or_without_a_max_is_refused(): void
    {
        foreach ([[RuleCatalog::cellScope('ema5-snapback', 'xau', 'INR'), '0.3'], [RuleCatalog::cellScope('ema5-snapback', 'xau', 'USDT'), '0.06'],
            [RuleCatalog::cellScope('ema-buy-15m', 'xag', 'USDT'), '1.5']] as [$scope, $q]) {
            try {
                $this->changes->request($this->user->id, $scope, ['size_qty' => $q]);
                $this->fail('refused expected '.$scope);
            } catch (AutoTradeChangeRefused) {
            }
        }
        $this->changes->request($this->user->id, RuleCatalog::cellScope('ema-buy-15m', 'xag', 'INR'), ['size_qty' => '1']);
        $this->assertSame(1, AutoTradeChange::query()->count());
    }

    public function test_the_cell_page_saves_its_own_size_with_the_password(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class, ['tab' => 'strategies'])
            ->assertSee('Size: Quantity from the SL (risk 0.5 % of wallet)')
            ->call('openCell', 'ema5-snapback', 'xau', 'INR')
            ->assertSee('EMA5 snap-back · Gold · INR wallet')
            ->assertSee('How the quantity is set')
            ->set('useDefault.size_method', false)->set('form.size_method', 'fixed')
            ->set('useDefault.size_qty', false)->set('form.size_qty', '0.1')
            ->call('askSave', 'cell')->set('password', 'secret-pw')->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['size_method', 'size_qty'], AutoTradeChange::query()->orderBy('id')->pluck('key')->all());
        $this->assertSame(RuleCatalog::cellScope('ema5-snapback', 'xau', 'INR'), AutoTradeChange::query()->value('scope'));
    }

    public function test_rules_and_size_open_in_place_with_a_sentence_and_the_changes_before_saving(): void
    {
        $this->actingAs($this->user);
        $t = Livewire::test(AutoTradePanel::class, ['tab' => 'strategies'])
            ->call('openCell', 'ema5-snapback', 'xau', 'INR')
            ->assertSet('tab', 'cell')
            ->assertSee('Automate a strategy')  // still the Strategies page
            ->assertSee('EMA5 snap-back · Gold · INR wallet · rules &amp; size', false)
            ->assertSee('Automation OFF (this is what it would do) · quantity from the SL · risk 0.5 % of the wallet · INR wallet')
            ->assertSee('±30 min of tier-1 news')
            ->assertDontSeeHtml('id="f-size_qty"')  // risk-based: no quantity box
            ->set('useDefault.size_method', false)->set('form.size_method', 'fixed_capped')
            ->set('useDefault.size_qty', false)->set('form.size_qty', '0.25')
            ->set('useDefault.risk_pct', false)->set('form.risk_pct', '0.25')
            ->assertSee('0.25 XAU · less when the SL is far · risk at most 0.25 % of the wallet')
            ->assertSeeHtml('id="f-size_qty"')
            ->assertSee('3 changes if you save')
            ->assertSee('riskier, from')   // a bigger fixed quantity waits
            ->assertSee('safer, at once'); // a lower risk works at once

        $t->call('openCell', 'ema5-snapback', 'xau', 'INR')->assertSet('tab', 'strategies');  // tapped again = closed
        $t->call('show', 'strategy', 'ema5-snapback')->assertSet('tab', 'strategy')->assertSee('EMA5 snap-back · rules for every market and wallet')
            ->call('show', 'strategy', 'ema5-snapback')->assertSet('tab', 'strategies');
    }

    public function test_an_inherit_box_moves_the_rule_and_its_level_together_and_refills_the_followed_value(): void
    {
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class)->call('openCell', 'ema5-snapback', 'xau', 'INR')
            ->assertSeeHtml('class="tg-check"')
            ->set('useDefault.chase_r', false)
            ->assertSet('useDefault.chase_level', false)
            ->set('form.chase_r', '0.5')
            ->set('useDefault.chase_r', true)
            ->assertSet('useDefault.chase_level', true)
            ->assertSet('form.chase_r', '0.3');  // back to the value it follows
    }

    private function onPaper(array $ir, string $market, int $trades): string
    {
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => $ir['name']]);
        $v = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        $v->forceFill(['ir' => $ir])->saveQuietly();
        StrategyStageChange::create(['strategy_version_id' => $v->id, 'market' => $market, 'stage' => 'paper', 'decided_by' => $this->user->id]);
        $dir = PaperRecord::dir();
        @mkdir($dir, 0777, true);
        file_put_contents($dir.'/v'.$v->id.'__'.$market.'.json', json_encode(['summary' => ['trades' => $trades], 'trades' => []]));

        return 'rule-'.$v->id;
    }

    public function test_nse_and_mcx_limits_start_unset_wait_and_reach_sentinel(): void
    {
        $e = $this->settings->forSentinel($this->user->id)['account'];
        $this->assertSame(['off', 'off', 'kotak', '0'], [$e['fo_nse'], $e['fo_mcx'], $e['fo_broker'], $e['fo_nse_risk_per_trade_inr']]);
        foreach (array_keys(json_decode(file_get_contents(base_path('config/live_orders.json')), true)['limits']) as $name) {
            $this->assertArrayHasKey('fo_nse_'.$name, $e);
            $this->assertArrayHasKey('fo_mcx_'.$name, $e);
        }
        $now = $this->at('2026-12-27 10:00');
        $r = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['fo_nse_risk_per_trade_inr' => '4,000', 'fo_nse' => 'on'], now: $now);
        $this->assertCount(2, $r['pending']);
        $this->assertStringContainsString('NSE · Loss of one trade, max: Not set → 4000 ₹', app(AutoTradeChangeText::class)->line($r['pending'][0]));
        $this->changes->applyDue($this->at('2026-12-28 00:31'));
        $e = $this->settings->forSentinel($this->user->id)['account'];
        $this->assertSame(['on', '4000'], [$e['fo_nse'], $e['fo_nse_risk_per_trade_inr']]);
        $off = $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['fo_nse' => 'off'], now: $now);
        $this->assertCount(1, $off['applied']);  // off is always at once
        $this->expectException(AutoTradeChangeRefused::class);
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['fo_nse_risk_per_trade_inr' => '400000']);
    }

    public function test_the_page_names_the_limits_still_missing(): void
    {
        $this->changes->request($this->user->id, RuleCatalog::SCOPE_ACCOUNT, ['fo_nse' => 'on', 'fo_nse_day_loss_inr' => '2500']);  // his own save, 27 Dec 2026
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class)->call('show', 'limits')->assertSee('No real order can go out on NSE yet')
            ->assertSee('Still to fill in: Loss of one trade, max · Planned loss of all open trades, max · Open trades, max · Lots a leg, max · Safety stop at the exchange.');
        $all = collect(RuleCatalog::account())->filter(fn ($d) => isset($d['zero']) && $d['group'] === 'NSE')->map(fn () => '1')->all();
        $this->assertSame([], RuleCatalog::missing('NSE', [], $all));
    }

    public function test_a_builder_rule_goes_to_one_click_on_this_page_after_its_paper_trades(): void
    {
        $this->app->useStoragePath($tmp = sys_get_temp_dir().'/tg-at-'.uniqid());
        @mkdir($tmp.'/framework/views', 0777, true);
        $legs = ['position' => ['legs' => [['side' => 'sell', 'kind' => 'CE']]], 'exit' => [['block' => 'time_exit', 'params' => ['at' => '15:15']]]];
        $early = $this->onPaper(['name' => 'Early straddle'] + $legs, 'nifty', 12);
        $ready = $this->onPaper(['name' => 'Ready straddle'] + $legs, 'nifty', 31);
        $this->onPaper(['name' => 'Gold rule with no legs'], 'xau', 40);
        $this->app->forgetInstance(AutoTradeSettings::class);

        $doc = app(AutoTradeSettings::class)->forSentinel($this->user->id);
        $this->assertSame([$early, $ready], array_keys($doc['builder_rules']));
        $changes = app(AutoTradeChangeService::class);
        try {
            $changes->request($this->user->id, RuleCatalog::SCOPE_MODE, [$early.'|nifty|INR' => 'one_click']);
            $this->fail('too early');
        } catch (AutoTradeChangeRefused $e) {
            $this->assertStringContainsString('12 of 30 paper trades', implode(' ', $e->errors));
        }
        $this->actingAs($this->user);
        Livewire::test(AutoTradePanel::class, ['tab' => 'strategies'])->call('show', 'strategies')
            ->assertSee('Early straddle')->assertSee('12 of 30 paper trades')->assertDontSee('Gold rule with no legs')
            ->call('toggleAutomate', $ready, 'nifty', 'INR')->call('askSave', 'modes')->set('password', 'secret-pw')->call('save')->assertHasNoErrors();
        $this->assertSame('one_click', app(AutoTradeSettings::class)->forSentinel($this->user->id)['builder_rules'][$ready]['modes']['nifty']['INR']);
        File::deleteDirectory($tmp);
    }
}
