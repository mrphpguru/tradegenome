<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\RulePieceRequest;
use App\Livewire\Admin\StrategyBuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

class StrategyBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_owner_can_open_the_builder(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/system/strategy-builder')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_super_admin' => true]))->get('/admin/system/strategy-builder')
            ->assertOk()->assertSee('Build a strategy');
    }

    public function test_a_rule_built_from_blank_reads_in_plain_words_and_saves_as_a_draft_ready_to_approve(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($owner)->test(StrategyBuilder::class)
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

        Livewire::actingAs($owner)->test(StrategyBuilder::class)
            ->set('ir.name', 'Traffic light')->set('ir.market', 'nifty')->set('ir.tf', '1m')->set('ir.tz', 'Asia/Kolkata')
            ->call('addStep', 'candle_pair')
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

        Livewire::actingAs($owner)->test(StrategyBuilder::class)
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
}
