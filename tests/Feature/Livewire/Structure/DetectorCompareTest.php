<?php

namespace Tests\Feature\Livewire\Structure;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Livewire\Structure\DetectorCompare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DetectorCompareTest extends TestCase
{
    use RefreshDatabase;

    private function fvg(int $formed, string $version): void
    {
        StructureFact::create([
            'fact_id' => hash('sha256', 'fvg'.$formed.$version), 'fact_type' => 'imbalance.fvg',
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $formed, 'confirmed_at_index' => $formed + 1,
            'direction' => 'bullish', 'price_ref' => ['shape' => 'zone', 'values' => ['top' => 12, 'bottom' => 10]],
            'attributes' => [], 'layer' => 4, 'detector' => 'fvg', 'detector_version' => '1',
            'params_version' => $version, 'schema_version' => '1',
        ]);
    }

    public function test_compare_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(DetectorCompare::class)->assertForbidden();
    }

    public function test_renders_the_version_diff(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        foreach ([3, 5, 7] as $i) {
            $this->fvg($i, '1');
        }
        $this->fvg(3, '2'); // v2 keeps only bar 3

        Livewire::test(DetectorCompare::class)
            ->set('symbol', 'NIFTY')->set('timeframe', 'm5')
            ->set('factType', 'imbalance.fvg')
            ->set('versionA', '1')->set('versionB', '2')
            ->assertSee('Added')->assertSee('Removed')->assertSee('Kept')
            ->assertSee('Detector Comparison');
    }
}
