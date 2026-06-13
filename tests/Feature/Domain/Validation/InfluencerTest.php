<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Models\Influencer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InfluencerTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_is_unique(): void
    {
        Influencer::create(['handle' => 'optionguru', 'name' => 'Option Guru']);

        $this->expectException(QueryException::class);
        Influencer::create(['handle' => 'optionguru', 'name' => 'Impersonator']);
    }

    public function test_has_many_calls_and_strategies(): void
    {
        $influencer = Influencer::create(['handle' => 'momomike', 'name' => 'Momo Mike']);
        $influencer->calls()->create([
            'instrument' => 'CRUDEOIL', 'direction' => 'bull', 'timeframe' => '1d',
            'called_at' => '2026-06-12 10:00:00', 'source_url' => 'https://youtu.be/a',
        ]);
        $influencer->strategies()->create(['name' => 'Gap-n-Go']);

        $this->assertCount(1, $influencer->calls);
        $this->assertCount(1, $influencer->strategies);
    }
}
