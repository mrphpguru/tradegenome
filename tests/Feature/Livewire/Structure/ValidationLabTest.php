<?php

namespace Tests\Feature\Livewire\Structure;

use App\Domain\MarketData\Structure\Models\FactReview;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Livewire\Structure\ValidationLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ValidationLabTest extends TestCase
{
    use RefreshDatabase;

    private function fact(string $type = 'swing.high', int $formed = 3): StructureFact
    {
        return StructureFact::create([
            'fact_id' => hash('sha256', $type.$formed), 'fact_type' => $type,
            'symbol' => 'NIFTY', 'timeframe' => 'm5',
            'formed_at_index' => $formed, 'confirmed_at_index' => $formed + 2,
            'direction' => 'neutral', 'price_ref' => ['shape' => 'level', 'values' => ['price' => 100.0]],
            'attributes' => ['scope' => 'external'], 'layer' => 1,
            'detector' => 'swing', 'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);
    }

    public function test_the_lab_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create()); // normal user
        Livewire::test(ValidationLab::class)->assertForbidden();
    }

    public function test_inspect_and_review_writes_the_canonical_dataset(): void
    {
        $this->actingAs($admin = User::factory()->create(['is_super_admin' => true]));
        $fact = $this->fact();

        Livewire::test(ValidationLab::class)
            ->set('symbol', 'NIFTY')->set('timeframe', 'm5')
            ->call('selectFact', $fact->fact_id)
            ->assertSet('selectedFactId', $fact->fact_id)
            ->assertSee('Fact Inspector')
            ->assertSee('swing.high')
            ->set('comment', 'clean external high')
            ->call('review', 'correct');

        $review = FactReview::query()->where('fact_id', $fact->fact_id)->first();
        $this->assertNotNull($review);
        $this->assertSame('correct', $review->verdict);
        $this->assertSame('clean external high', $review->comment);
        $this->assertSame($admin->id, $review->reviewer_id);
        $this->assertSame('swing.high', $review->fact_type);   // denormalized for stats
    }

    public function test_stats_reflect_reviews(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        $a = $this->fact('swing.high', 3);
        $this->fact('swing.high', 9); // a second, unreviewed

        Livewire::test(ValidationLab::class)
            ->set('symbol', 'NIFTY')->set('timeframe', 'm5')
            ->call('selectFact', $a->fact_id)
            ->call('review', 'correct')
            ->assertSee('swing.high')
            ->assertSee('100%');   // accuracy = 1 correct / 1 reviewed (the 2nd fact is still pending)
    }
}
