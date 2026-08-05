<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Enums\Timeframe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ONE granularity vocabulary, project-wide.
 *
 * The two enums once spelled the same timeframes in opposite orders ('1m' vs 'm1'), and the
 * codebase carried three translation tables between them. Every one was a place a value could
 * cross a boundary unconverted, and two of them silently did — a policy value written into the
 * fact store, and a watermark lookup that matched nothing and re-fetched five days a minute.
 *
 * These assertions exist so that divergence fails here instead of in production.
 */
class GranularityVocabularyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_timeframe_is_a_valid_granularity_with_the_same_spelling(): void
    {
        foreach (Timeframe::cases() as $timeframe) {
            $this->assertNotNull(
                Granularity::tryFrom($timeframe->value),
                "Timeframe::{$timeframe->name} = '{$timeframe->value}' is not a Granularity value — "
                .'the two vocabularies have diverged again.'
            );
        }
    }

    /** The fact-store spelling: leading unit letter, then the count. */
    public function test_the_canonical_spelling_is_unit_first(): void
    {
        foreach (Timeframe::cases() as $timeframe) {
            $this->assertMatchesRegularExpression(
                '/^[mhd]\d+$/',
                $timeframe->value,
                "Timeframe::{$timeframe->name} must be spelled unit-first ('m1'), not count-first ('1m')."
            );
        }
    }

    public function test_the_seeded_policy_granularity_is_honourable_by_the_enum(): void
    {
        foreach ((array) config('marketdata.futures.policies', []) as $policy) {
            if (($policy['granularity'] ?? null) === null) {
                continue;
            }

            $this->assertNotNull(
                Timeframe::tryFrom((string) $policy['granularity']),
                'A seeded policy names a granularity the acquisition layer cannot honour: '
                .$policy['granularity']
            );
        }
    }

    /** A policy row the enum cannot parse is skipped as unhonourable — so none may exist. */
    public function test_no_stored_policy_uses_a_foreign_granularity(): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => 1, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => 60,
            'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $foreign = DB::table('collection_policies')
            ->whereNotNull('granularity')
            ->pluck('granularity')
            ->unique()
            ->reject(fn ($g) => Timeframe::tryFrom((string) $g) !== null)
            ->all();

        $this->assertSame([], array_values($foreign),
            'collection_policies holds granularity tokens the Timeframe enum cannot parse.');
    }
}
