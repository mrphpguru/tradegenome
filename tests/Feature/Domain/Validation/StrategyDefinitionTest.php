<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StrategyDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_stores_ruleset_json_and_enum_casts(): void
    {
        $ruleset = [
            'entries' => [['indicator' => 'rsi', 'operator' => 'lt', 'value' => 30]],
            'exits' => [['kind' => 'target', 'value' => 2.0], ['kind' => 'stop', 'value' => 1.0]],
            'risk' => ['sizeR' => 1.0, 'rr' => 2.0],
        ];

        $strategy = StrategyDefinition::create([
            'name' => 'RSI Reversal', 'instrument_scope' => ['NIFTY', 'BANKNIFTY'],
            'timeframe' => '15m', 'style' => Style::Intraday, 'ruleset' => $ruleset,
            'status' => StrategyStatus::Encoded, 'source_url' => 'https://youtu.be/xyz',
        ]);

        $fresh = $strategy->fresh();
        // Loose compare: JSON doesn't preserve 2.0 vs 2 for whole numbers — fine for a ruleset.
        $this->assertEquals($ruleset, $fresh->ruleset);               // JSON round-trip
        $this->assertSame(['NIFTY', 'BANKNIFTY'], $fresh->instrument_scope);
        $this->assertSame(Style::Intraday, $fresh->style);            // enum cast
        $this->assertSame(StrategyStatus::Encoded, $fresh->status);   // enum cast
    }

    public function test_influencer_and_creator_are_optional(): void
    {
        // A house/global strategy: no influencer, no user.
        $strategy = StrategyDefinition::create(['name' => 'House VWAP', 'status' => StrategyStatus::Draft]);

        $this->assertNull($strategy->influencer_id);
        $this->assertNull($strategy->created_by);
        $this->assertNull($strategy->influencer);
        $this->assertSame(StrategyStatus::Draft, $strategy->fresh()->status);
    }
}
