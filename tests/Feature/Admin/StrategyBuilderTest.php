<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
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
}
