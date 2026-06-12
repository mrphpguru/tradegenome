<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\RegimeClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class RegimeClassifierTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<int, float> $prices */
    private function day(string $instrument, string $date, array $prices): void
    {
        foreach ($prices as $i => $px) {
            OptionChainCapture::create([
                'underlying' => $instrument, 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
                'captured_at' => sprintf('%s 09:%02d:00', $date, 15 + $i),
                'future_ref' => $px, 'atm_strike' => $px, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
            ]);
        }
    }

    public function test_classifies_a_session_from_the_front_future_path(): void
    {
        $c = app(RegimeClassifier::class);

        $this->day('DOWN', '2026-06-11', [100, 99.5, 99, 98.5]);   // net -1.5%
        $this->day('UP', '2026-06-11', [100, 100.5, 101, 101.2]);  // net +1.2%
        $this->day('FLAT', '2026-06-11', [100, 100.05, 99.98, 100.02]); // range ~0.07%
        $this->day('CHOP', '2026-06-11', [100, 101.2, 98.9, 100.05]); // range ~2.3%, net ~flat

        $this->assertSame('Trending Down', $c->classify('DOWN', '2026-06-11'));
        $this->assertSame('Trending Up', $c->classify('UP', '2026-06-11'));
        $this->assertSame('Low Volatility', $c->classify('FLAT', '2026-06-11'));
        $this->assertSame('Volatile', $c->classify('CHOP', '2026-06-11'));
        $this->assertSame('Unknown', $c->classify('NOPE', '2026-06-11')); // no captures
    }

    public function test_breakdown_buckets_tagged_outcomes_by_regime_in_canonical_order(): void
    {
        $tagged = new Collection([
            ['regime' => 'Range Bound', 'scored' => true, 'correct' => false],
            ['regime' => 'Trending Down', 'scored' => true, 'correct' => true],
            ['regime' => 'Trending Down', 'scored' => true, 'correct' => true],
            ['regime' => 'Trending Down', 'scored' => false, 'correct' => false],
        ]);

        $rows = app(RegimeClassifier::class)->breakdown($tagged);

        // Trending Down sorts before Range Bound (canonical order).
        $this->assertSame('Trending Down', $rows[0]['regime']);
        $this->assertSame(3, $rows[0]['signals']);
        $this->assertSame(2, $rows[0]['scored']);
        $this->assertSame(100, $rows[0]['accuracy']); // 2 correct / 2 scored
        $this->assertSame('Range Bound', $rows[1]['regime']);
        $this->assertSame(0, $rows[1]['accuracy']);    // 0 correct / 1 scored
    }
}
