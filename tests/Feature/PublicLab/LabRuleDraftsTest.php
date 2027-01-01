<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Livewire\Admin\LabRequests;
use App\Livewire\Admin\StrategyBuilder;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** SB-3: AI rule drafts are imported, checked, changed by the owner and approved into a stored version. */
class LabRuleDraftsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-drafts-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir.'/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function draftFile(array $over = []): string
    {
        $path = $this->dir.'/request-12.json';
        File::put($path, json_encode($over + [
            'draft_version' => 1, 'request_id' => 12, 'url' => 'https://youtu.be/ci24AdpcRaA', 'model' => 'gemini-2.5-flash',
            'summary' => 'Trade the London open in the Asia trend after a pullback.',
            'ir' => RuleBlocksTest::londonPullback(),
            'choices' => [['at' => 'target.params.r', 'question' => 'Target: the video says "at least 1R"', 'options' => [1, 1.5, 2], 'mark' => '9:02']],
            'marks' => ['setup[0]' => '1:05', 'entry' => '6:12'],
            'not_fitting' => [],
        ]));

        return $path;
    }

    public function test_a_good_draft_waits_for_the_owner_and_importing_twice_keeps_one(): void
    {
        $file = $this->draftFile();
        $this->artisan('lab:draft-import', ['files' => [$file]])->assertSuccessful();
        $this->artisan('lab:draft-import', ['files' => [$file]])->assertSuccessful();

        $this->assertSame(1, LabRuleDraft::count());
        $d = LabRuleDraft::first();
        $this->assertSame(LabDraftStatus::Pending, $d->status);
        $this->assertSame(12, $d->request_id);
        $this->assertSame([], $d->errors);
    }

    /** PA-10 (24 Dec 2026): a video's trend line, its check and its stop at the line, written as the AI prompt says, fit. */
    public function test_a_trend_line_draft_fits_the_blocks(): void
    {
        $ir = array_replace(RuleBlocksTest::londonPullback(), [
            'key' => 'trend-line-break', 'tf' => '15m', 'direction_from' => 'line',
            'setup' => [['id' => 'line', 'block' => 'trend_line', 'window' => ['from' => '08:00', 'to' => '16:00'], 'params' => ['tf' => '15m', 'what' => 'break', 'join' => 'wick', 'touches' => 3, 'slope' => 'both', 'swing' => 5, 'confirm' => 'first']]],
            'ways' => [['side' => 'long', 'all' => [['block' => 'trend_line_side', 'params' => ['tf' => '1h', 'side' => 'above', 'join' => 'wick', 'touches' => 2, 'slope' => 'both', 'swing' => 5]]]],
                ['side' => 'short', 'all' => [['block' => 'price_vs_ema', 'params' => ['tf' => '15m', 'period' => 200, 'side' => 'below']]]]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'line', 'offset_pts' => 1, 'min_atr' => 1]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]], 'manage' => [],
        ]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'choices' => [], 'marks' => []])]])->assertSuccessful();

        $d = LabRuleDraft::first();
        $this->assertSame([], $d->errors);
        $this->assertSame(LabDraftStatus::Pending, $d->status);
    }

    public function test_a_level_draft_fits_the_blocks(): void
    {
        $ir = array_replace(RuleBlocksTest::londonPullback(), [
            'key' => 'prev-day-false-break', 'tf' => '15m', 'direction_from' => 'lv',
            'setup' => [['id' => 'lv', 'block' => 'level', 'window' => ['from' => '08:00', 'to' => '16:00'], 'params' => ['tf' => '15m', 'what' => 'sweep', 'items' => ['lvl:prev_day', 'session:asia'], 'confirm' => 'first']]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'line', 'offset_pts' => 1, 'min_atr' => 1]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]], 'manage' => [],
        ]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'choices' => [], 'marks' => []])]])->assertSuccessful();
        $this->assertSame([], LabRuleDraft::first()->errors);
    }

    public function test_a_market_structure_draft_fits_the_blocks(): void
    {
        $ir = array_replace(RuleBlocksTest::londonPullback(), [
            'key' => 'choch-comeback', 'tf' => '15m', 'direction_from' => 'ms',
            'setup' => [['id' => 'ms', 'block' => 'structure', 'window' => ['from' => '08:00', 'to' => '16:00'], 'params' => ['tf' => '15m', 'what' => 'turn_back', 'swing' => 5]]],
            'ways' => [['side' => 'any', 'all' => [['block' => 'structure_side', 'params' => ['tf' => '1h', 'side' => 'with_direction', 'swing' => 5]]]]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'line', 'offset_pts' => 1, 'min_atr' => 1]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]], 'manage' => [],
        ]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'choices' => [], 'marks' => []])]])->assertSuccessful();
        $this->assertSame([], LabRuleDraft::first()->errors);
    }

    public function test_a_candle_shape_draft_fits_the_blocks(): void
    {
        $ir = array_replace(RuleBlocksTest::londonPullback(), [
            'key' => 'pin-at-prev-day', 'tf' => '15m', 'direction_from' => 'cs',
            'setup' => [['id' => 'cs', 'block' => 'candle_shape', 'window' => ['from' => '08:00', 'to' => '16:00'], 'params' => ['tf' => '15m', 'what' => 'rejection', 'where' => 'level', 'items' => ['lvl:prev_day'], 'swing' => 5]]],
            'ways' => [['side' => 'any', 'all' => [['block' => 'candle_side', 'params' => ['tf' => '1h', 'what' => 'strong', 'side' => 'with_direction']]]]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'swing', 'offset_pts' => 1, 'min_atr' => 1]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]], 'manage' => [],
        ]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'choices' => [], 'marks' => []])]])->assertSuccessful();
        $this->assertSame([], LabRuleDraft::first()->errors);
    }

    public function test_a_zone_draft_fits_the_blocks(): void
    {
        $ir = array_replace(RuleBlocksTest::londonPullback(), [
            'key' => 'double-top-sweep', 'tf' => '15m', 'direction_from' => 'zn',
            'setup' => [['id' => 'zn', 'block' => 'zone', 'window' => ['from' => '08:00', 'to' => '16:00'], 'params' => ['tf' => '15m', 'what' => 'sweep', 'zone' => 'equal_hl', 'touches' => 3, 'swing' => 5]]],
            'ways' => [['side' => 'any', 'all' => [['block' => 'zone_side', 'params' => ['tf' => '1h', 'zone' => 'sr_zone', 'side' => 'with_direction', 'swing' => 5]]]]],
            'entry' => ['block' => 'order', 'params' => ['type' => 'close', 'at' => 'signal_candle']],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'line', 'offset_pts' => 1, 'min_atr' => 1]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]], 'manage' => [],
        ]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'choices' => [], 'marks' => []])]])->assertSuccessful();
        $this->assertSame([], LabRuleDraft::first()->errors);
    }

    public function test_a_draft_that_does_not_fit_needs_a_person(): void
    {
        $ir = RuleBlocksTest::londonPullback();
        $ir['setup'][0]['block'] = 'volume_profile';
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'not_fitting' => ['Only when volume is above average']])]])->assertSuccessful();

        $d = LabRuleDraft::first();
        $this->assertSame(LabDraftStatus::NeedsPerson, $d->status);
        $this->assertSame(['Only when volume is above average'], $d->not_fitting);
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertFailed();
        $this->assertSame(0, StrategyVersion::count());
    }

    public function test_approve_stores_a_fixed_version_and_writes_it_for_the_nightly_test(): void
    {
        User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        app(DecideRuleDraft::class)->change($d, 'target.params.r', 2);
        $this->assertSame(2, $d->fresh()->ir['target']['params']['r']);

        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertSuccessful();

        $d->refresh();
        $v = $d->version;
        $this->assertSame(LabDraftStatus::Approved, $d->status);
        $this->assertSame(2, $v->ir['target']['params']['r']);
        $this->assertSame(64, strlen($v->ir_hash));
        $this->assertStringContainsString('Target: 2 R', $v->entry_rules);
        $files = File::glob(DecideRuleDraft::exportDir().'/london-pullback.v*.json');
        $this->assertCount(1, $files);
        $out = json_decode(File::get($files[0]), true);
        $this->assertSame($v->id, $out['version_id']);
        $this->assertSame($v->ir_hash, $out['ir_hash']);
        $this->assertSame(12, $out['request_id']);
        $parts = array_column($out['sheet']['rules'], 'part');
        foreach (['idea', 'setup', 'entry', 'stop', 'target', 'exit', 'risk', 'costs'] as $needed) {
            $this->assertContains($needed, $parts);
        }
        $byPart = array_column($out['sheet']['rules'], null, 'part');
        $this->assertStringStartsWith('Trade the London open in the Asia trend after a pullback. This is our reading', $byPart['idea']['text']);
        $this->assertSame('2 R.', $byPart['target']['text']);
        $this->assertSame('6:12', $byPart['entry']['at']);
        $this->assertStringContainsString('{fee_pct}', $byPart['costs']['text']);

        $this->expectException(\LogicException::class);
        $v->update(['ir' => ['changed' => true]]);
    }

    public function test_a_decided_draft_cannot_be_decided_or_changed_again(): void
    {
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'reject', '--note' => 'needs order flow'])->assertSuccessful();
        $this->assertSame(LabDraftStatus::Rejected, $d->fresh()->status);
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertFailed();
    }

    public function test_the_owner_renames_a_strategy_with_the_pencil(): void
    {
        // owner 1 Jan 2027: "why not give pencil button to save name"
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->call('decide', 'approve')->assertHasNoErrors();
        $d->refresh();
        $hash = $d->version->ir_hash;
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])->assertSee('Rename this strategy', false)
            ->call('rename', $d->id, '  Tokyo Open POI   Reaction ')->assertHasNoErrors()->assertSee('Renamed to Tokyo Open POI Reaction.')
            ->assertSee('Tokyo Open POI Reaction')
            ->call('rename', $d->id, 'x')->assertHasErrors('rename');
        $d->refresh();
        $this->assertSame('Tokyo Open POI Reaction', $d->ir['name']);
        $this->assertSame('Tokyo Open POI Reaction', $d->version->strategy->name);
        $this->assertSame($hash, $d->version->fresh()->ir_hash, 'a saved version is never changed');
    }

    public function test_the_owner_reviews_picks_and_approves_on_the_test_requests_page(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();

        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('request #12')->assertSee('Waiting for your OK')
            ->assertSee('Trade the London open in the Asia trend after a pullback.')
            ->assertSee('Pullback in 07:00–08:00 London')->assertSee("AI's choice", false)->assertSee('▶ 6:12')
            ->assertSee('✓ Approve');

        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])
            ->call('pick', 0, 2)->assertSee('Target: the video says')
            ->call('decide', 'approve')->assertHasNoErrors()->assertSee('approved. Test it now below; otherwise the nightly run tests it.');

        $d->refresh();
        $this->assertSame(LabDraftStatus::Approved, $d->status);
        $this->assertSame($owner->id, $d->decided_by);
        $this->assertSame(2, $d->version->ir['target']['params']['r']);
    }

    public function test_a_bad_edit_is_refused_and_the_draft_needs_a_person(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();

        Livewire::actingAs($owner)->test(StrategyBuilder::class, ['draftId' => $d->id])
            ->set('ir.target.params.kind', 'level')->assertSee('The target: fill in “level”.')
            ->call('save')->assertRedirect(route('system.lab-requests', ['draft' => $d->id]));
        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])
            ->assertSee('target.params.level: is required for this choice')->assertDontSee('✓ Approve');
        $this->assertSame(LabDraftStatus::NeedsPerson, $d->fresh()->status);
    }

    public function test_the_ai_reply_as_it_came_back_is_kept_and_shown_and_resending_updates_the_same_draft(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['raw' => "```json\n{\"ir\": \"<x>\"}\n```"])]])->assertSuccessful();

        $this->assertSame(1, LabRuleDraft::count());
        $d = LabRuleDraft::first();
        $this->assertStringContainsString('"ir"', $d->raw);
        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee("The AI's reply as it came back", false)->assertSee('{"ir": "<x>"}');
    }

    public function test_a_draft_marked_not_testable_can_be_reopened_and_approved(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'reject'])->assertSuccessful();

        Livewire::actingAs($owner)->test(LabRequests::class, ['draftId' => $d->id])
            ->assertSee('Reopen this draft')->call('reopen')->assertSee('reopened')->assertSee('✓ Approve')
            ->call('decide', 'approve')->assertHasNoErrors();
        $this->assertSame(LabDraftStatus::Approved, $d->fresh()->status);
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'reopen'])->assertFailed();
    }

    public function test_the_transcript_with_video_times_is_kept_and_shown_with_links_to_that_moment(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['transcript' => [['at' => '7:06', 'text' => 'Mark the high and low of a red candle followed by a green one.'], ['bad' => 1]]])]])->assertSuccessful();

        $d = LabRuleDraft::first();
        $this->assertSame([['at' => '7:06', 'text' => 'Mark the high and low of a red candle followed by a green one.']], $d->transcript);
        $this->actingAs($owner)->get('/admin/system/lab-requests?draft='.$d->id)->assertOk()
            ->assertSee('What the video says')->assertSee('https://youtu.be/ci24AdpcRaA?t=426s', false);
    }

    public function test_the_videos_example_trades_are_kept_for_the_fidelity_check(): void
    {
        // SB-4 P4: the examples go to the factory through lab:factory readings
        $ex = [['at' => '6:24', 'symbol' => 'GC', 'date' => '2026-01-13', 'time' => '19:31', 'side' => 'short', 'entry' => 3756.0], ['at' => '7:00', 'side' => 'sideways']];
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['examples' => $ex])]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->assertEquals([$ex[0]], $d->examples);
        $this->artisan('lab:factory', ['action' => 'readings', 'id' => $d->id])->expectsOutputToContain('"examples":[{"at":"6:24","symbol":"GC"')->assertSuccessful();
    }

    public function test_a_videos_instrument_fills_the_builders_first_screen(): void
    {
        // owner 28 Dec 2026: "program must fill the builder first screen": XAUUSD -> Crypto gold perpetual, MCX only when named
        $M = \App\Domain\StrategyCompiler\Blocks\MarketPacks::class;
        $x = $M::fromVideo(['symbol' => 'XAUUSD', 'kind' => 'spot', 'exchange' => null, 'tf' => '5m', 'at' => '2:21']);
        $this->assertSame(['crypto', 'xau', 'xau', 'perpetual', '5m'], [$x['pack'], $x['asset'], $x['market'], $x['trade'], $x['tf']]);
        $this->assertStringContainsString('From the video: XAUUSD on the 5m chart (2:21)', $x['said'][0]);
        $m = $M::fromVideo(['symbol' => 'GOLD', 'kind' => 'futures', 'exchange' => 'MCX', 'tf' => '15m']);
        $this->assertSame(['mcx', 'mcx_gold', 'futures'], [$m['pack'], $m['asset'], $m['trade']]);
        $n = $M::fromVideo(['symbol' => 'NIFTY 50', 'kind' => 'options', 'tf' => '2m']);
        $this->assertSame(['nse', 'options', '3m'], [$n['pack'], $n['trade'], $n['tf']]);
        $this->assertStringContainsString('the nearest the builder offers is 3M', $n['said'][1]);
        $this->assertNull($M::fromVideo(['symbol' => 'NQ']));

        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['instrument' => ['symbol' => 'XAUUSD', 'kind' => 'spot', 'exchange' => null, 'tf' => '5m', 'at' => '2:21']])]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->assertSame('crypto', $d->ir['source']['instrument']['pack']);
        $owner = User::factory()->create(['is_super_admin' => true]);
        \Livewire\Livewire::actingAs($owner)->test(\App\Livewire\Admin\StrategyBuilder::class, ['draftId' => $d->id])
            ->assertSet('stage', 'market')->assertSet('pickPack', 'crypto')->assertSet('pickAsset', 'xau')->assertSet('pickTf', '5m')
            ->assertSee('From the video: XAUUSD on the 5m chart (2:21)');
    }

    public function test_older_reads_are_mended_and_every_step_is_said(): void
    {
        // 30 Dec 2026, the 12 videos again: within_bars inside the window, an entry at a range with no side, direction from a
        // step that gives none (video 5's read of 15 Dec); a rule of two steps says both on screen 2
        $ir = \Tests\Feature\StrategyCompiler\RuleBlocksTest::asiaSweep();
        $ir['market'] = 'nifty';
        $ir['tz'] = 'Asia/Kolkata';
        $ir['tf'] = '1m';
        $ir['ways'] = [];
        $ir['setup'] = [['id' => 'pair', 'block' => 'candle_pair', 'window' => ['from' => '09:15', 'to' => '15:30'], 'params' => ['tf' => '1m', 'colours' => 'either', 'skip_first' => 1]],
            ['id' => 'trigger', 'block' => 'break', 'window' => ['within_bars' => 1], 'params' => ['level' => 'pair', 'by' => 'wick', 'tf' => '1m']]];
        $ir['direction_from'] = 'pair';
        $ir['entry'] = ['block' => 'order', 'params' => ['type' => 'stop', 'at' => 'pair', 'offset_pts' => 0, 'valid_bars' => 1]];
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'level', 'level' => 'pair.near', 'offset_pts' => 0]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'marks' => ['setup[0]' => '03:07', 'setup[1]' => '04:34']])]])->assertSuccessful();
        $d = LabRuleDraft::latest('id')->first();
        $this->assertSame(1, $d->ir['setup'][1]['within_bars']);
        $this->assertArrayNotHasKey('window', $d->ir['setup'][1]);
        $this->assertSame('pair.far', $d->ir['entry']['params']['at']);
        $this->assertSame('trigger', $d->ir['direction_from']);
        $this->assertSame([], app(\App\Domain\StrategyCompiler\Blocks\IrValidator::class)->validate($d->ir));
        $this->assertStringStartsWith('Step 1 (3:07): Candle pair', $d->ir['source']['steps']['start'][0]);
        $this->assertStringStartsWith('Step 2 (4:34): Break', $d->ir['source']['steps']['start'][1]);
        $this->assertStringContainsString('The near side of the candle pair (step 1)', $d->ir['source']['steps']['exit'][0]);
    }

    public function test_a_video_fills_which_way_and_how_much_and_says_so(): void
    {
        // owner 29 Dec 2026: "fill the step 3 and 4": the way and its checks with the video's times; the size from the video or our default
        $ir = \Tests\Feature\StrategyCompiler\RuleBlocksTest::asiaSweep();
        $ir['setup'] = [['id' => 's', 'block' => 'level', 'window' => ['session' => 'london', 'minutes' => 180], 'params' => ['tf' => '5m', 'what' => 'sweep', 'items' => ['session:asia_range'], 'confirm' => 'first']]];
        $ir['direction_from'] = 's';
        $ir['tf'] = '5m';
        $ir['stop'] = ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]];
        $ir['target'] = ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]];
        $ir['ways'] = [['side' => 'any', 'all' => [['block' => 'bias_side', 'params' => ['side' => 'with_direction']]]]];
        $marks = ['setup[0]' => '07:13', 'ways[0].all[0]' => '03:40'];  // no stop / target times: said as our choice
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'marks' => $marks])]])->assertSuccessful();
        $d = LabRuleDraft::latest('id')->first();
        $this->assertSame(['With the signal: buy or sell as the start says (7:13).', 'Only if: Bias (Sentinel) (3:40).'], $d->ir['source']['steps']['way']);  // "07:13" is written 7:13 (30 Dec 2026)
        $this->assertStringContainsString("The video gives no size or risk: the builder's default", $d->ir['source']['steps']['size'][0]);
        $exit = $d->ir['source']['steps']['exit'];  // screen 5 (owner 29 Dec 2026: "next left screen")
        $this->assertStringStartsWith('Stop (our choice: the video does not say): ', $exit[0]);
        $this->assertStringStartsWith('Target (our choice: the video does not say): ', $exit[1]);
        $this->assertContains('At most 5 trades a day.', $exit);

        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => array_replace($ir, ['key' => 'k2']), 'marks' => $marks, 'money' => ['risk_pct' => 1, 'risk_amount' => null, 'leverage' => 5, 'currency' => 'USD', 'at' => '12:30']])]])->assertSuccessful();
        $d = LabRuleDraft::latest('id')->first();
        $this->assertSame(['wallet' => 'usdt', 'mode' => 'pct', 'value' => 1.0, 'leverage' => 5.0], ['wallet' => $d->ir['money']['wallet'], 'mode' => $d->ir['money']['size']['mode'], 'value' => (float) $d->ir['money']['size']['value'], 'leverage' => (float) $d->ir['money']['leverage']]);
        $this->assertSame(['From the video: risk 1% of the account per trade (12:30).', 'From the video: 5× leverage (12:30).'], $d->ir['source']['steps']['size']);
        $this->assertSame([], array_values(array_filter($d->ir['source']['steps']['size'], fn ($l) => str_contains($l, 'our choice'))));
    }
}
