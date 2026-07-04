<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\MarketData\Structure\Strategy\CreateStrategyFromPlaybook;
use App\Livewire\Lab\StructureStrategyBuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Structure Strategy Builder (todo): editing a cloned playbook's OWN spec (conditions + risk),
 * saving back to metadata_json.structure without touching the source playbook. Family-driven schema.
 */
class StructureStrategyBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_loads_the_strategy_spec_and_shows_provenance(): void
    {
        $this->actingAs($user = User::factory()->create());
        $s = app(CreateStrategyFromPlaybook::class)->create('bos_fvg_momentum', 'NIFTY', 'm5', $user);

        Livewire::test(StructureStrategyBuilder::class, ['strategy' => $s])
            ->assertSet('direction', 'bullish')
            ->assertSet('logic', 'all')
            ->assertSet('targetR', 2.0)
            ->assertSee('Break of Structure')      // schema-driven condition label
            ->assertSee('House Playbook v1.0');     // provenance
    }

    public function test_editing_conditions_and_risk_saves_to_the_strategy_only(): void
    {
        $this->actingAs($user = User::factory()->create());
        $s = app(CreateStrategyFromPlaybook::class)->create('bos_fvg_momentum', 'NIFTY', 'm5', $user);

        Livewire::test(StructureStrategyBuilder::class, ['strategy' => $s])
            ->set('targetR', 3.0)
            ->set('logic', 'any')
            ->set('cooldown', 5)
            ->set('entry.0.enabled', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', fn ($v) => is_string($v));

        $spec = $s->fresh()->metadata_json['structure'];
        $this->assertEquals(3.0, $spec['risk']['target_r']);
        $this->assertSame('any', $spec['logic']);
        $this->assertEquals(5, $spec['risk']['cooldown']);
        $this->assertFalse($spec['entry'][0]['enabled']);
        // The source playbook is untouched — it's code-config, this only edits the user's copy.
        $this->assertSame(2.0, \App\Domain\MarketData\Structure\Strategy\PlaybookCatalog::get('bos_fvg_momentum')->targetR);
    }

    public function test_only_the_owner_can_edit(): void
    {
        $owner = User::factory()->create();
        $s = app(CreateStrategyFromPlaybook::class)->create('bos_fvg_momentum', 'NIFTY', 'm5', $owner);

        $this->actingAs(User::factory()->create()); // someone else
        Livewire::test(StructureStrategyBuilder::class, ['strategy' => $s])->assertForbidden();
    }
}
