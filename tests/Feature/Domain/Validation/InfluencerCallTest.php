<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\CallType;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Models\InfluencerCall;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InfluencerCallTest extends TestCase
{
    use RefreshDatabase;

    private function influencer(): Influencer
    {
        return Influencer::create(['handle' => 'optionguru', 'name' => 'Option Guru']);
    }

    /** @return array<string, mixed> */
    private function callAttributes(): array
    {
        return [
            'instrument' => 'NIFTY', 'direction' => Direction::Bull, 'timeframe' => '5m',
            'called_at' => '2026-06-12 09:30:00', 'source_url' => 'https://youtu.be/abc?t=120',
        ];
    }

    public function test_stores_raw_facts_with_enum_casts_and_metadata(): void
    {
        $call = $this->influencer()->calls()->create($this->callAttributes() + [
            'entry_zone' => 24800, 'target' => 25000, 'stop' => 24700,
            'call_type' => CallType::LiveTrade, 'confidence_note' => 'high conviction',
            'metadata_json' => ['clip' => 3, 'tags' => ['breakout']],
        ]);

        $fresh = $call->fresh();
        $this->assertSame(Direction::Bull, $fresh->direction);          // enum cast
        $this->assertSame(CallType::LiveTrade, $fresh->call_type);      // enum cast
        $this->assertSame(['clip' => 3, 'tags' => ['breakout']], $fresh->metadata_json);
        $this->assertSame('high conviction', $fresh->confidence_note);

        // Raw facts only — no derived/outcome columns exist on the table.
        foreach (['outcome', 'result', 'regime', 'mfe', 'mae', 'ret_close', 'score'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $fresh->getAttributes());
        }
    }

    public function test_call_type_defaults_to_trade(): void
    {
        $call = $this->influencer()->calls()->create($this->callAttributes());

        $this->assertSame(CallType::Trade, $call->fresh()->call_type);
    }

    public function test_source_url_is_required(): void
    {
        $this->expectException(QueryException::class);

        $attributes = $this->callAttributes();
        unset($attributes['source_url']);
        $this->influencer()->calls()->create($attributes);
    }

    public function test_belongs_to_its_influencer(): void
    {
        $call = $this->influencer()->calls()->create($this->callAttributes());

        $this->assertSame('optionguru', $call->influencer->handle);
    }
}
