<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainPatternOccurrence;
use App\Domain\MarketData\Services\IntelligenceScorecard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntelligenceScorecardTest extends TestCase
{
    use RefreshDatabase;

    private function occ(string $pattern, string $dir, string $result, float $retClose, int $i = 0): void
    {
        $at = sprintf('2026-06-11 10:%02d:00', $i);
        $capture = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => 100, 'atm_strike' => 100,
            'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);

        OptionChainPatternOccurrence::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $capture->id,
            'captured_at' => $at, 'pattern_name' => $pattern, 'direction' => $dir,
            'confidence' => 70, 'ret_30m' => $retClose, 'ret_close' => $retClose, 'result' => $result,
        ]);
    }

    public function test_category_accuracy_weights_into_a_transparent_overall_score(): void
    {
        // Structure category: 'Bullish Expansion' — 4 Correct / 1 Incorrect = 80%.
        $this->occ('Bullish Expansion', 'bull', 'Correct', 1.0, 1);
        $this->occ('Bullish Expansion', 'bull', 'Correct', 1.2, 2);
        $this->occ('Bullish Expansion', 'bull', 'Correct', 0.8, 3);
        $this->occ('Bullish Expansion', 'bull', 'Correct', 0.9, 4);
        $this->occ('Bullish Expansion', 'bull', 'Incorrect', -0.5, 5);

        // Alert category: 'Fresh Put Wall' — 1 Correct / 1 Incorrect = 50%.
        $this->occ('Fresh Put Wall', 'bull', 'Correct', 0.6, 6);
        $this->occ('Fresh Put Wall', 'bull', 'Incorrect', -0.4, 7);

        $card = app(IntelligenceScorecard::class)->build('TIDX');

        $this->assertSame(80, $card['components']['structure']);
        $this->assertSame(50, $card['components']['alert']);
        $this->assertNull($card['components']['pattern']);   // no flow occurrences
        $this->assertNull($card['components']['commentary']); // no commentary snapshots

        // Overall is weighted only over present components: (80*20 + 50*20) / 40 = 65.
        $this->assertSame(65, $card['overall']);
        $this->assertSame(['commentary' => 30, 'pattern' => 30, 'alert' => 20, 'structure' => 20], $card['weights']);
    }

    public function test_pattern_rows_require_the_minimum_sample(): void
    {
        foreach (range(1, 6) as $i) {
            $this->occ('Put Writing Dominant', 'bull', 'Correct', 1.0, $i); // flow, 6 samples
        }
        $this->occ('Call Writing Dominant', 'bear', 'Correct', -1.0, 99);   // flow, 1 sample

        $card = app(IntelligenceScorecard::class)->build('TIDX');

        $names = $card['patternRows']->pluck('name')->all();
        $this->assertContains('Put Writing Dominant', $names);
        $this->assertNotContains('Call Writing Dominant', $names); // below min sample

        $row = $card['patternRows']->firstWhere('name', 'Put Writing Dominant');
        $this->assertSame(6, $row['occurrences']);
        $this->assertSame(1.0, $row['expectancy']); // bull → +avgClose
        $this->assertSame('Low', $row['tier']);     // 6 occ → Low statistical confidence
    }
}
