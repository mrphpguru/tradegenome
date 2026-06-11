<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;
use App\Domain\MarketData\Services\CommentaryValidation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommentaryValidationTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $price): OptionChainCapture
    {
        return OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $price, 'atm_strike' => $price, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
    }

    private function snapshot(int $captureId, int $bull, int $bear): OptionChainCommentarySnapshot
    {
        return OptionChainCommentarySnapshot::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $captureId,
            'headline' => 'Test', 'summary' => '...', 'confidence' => 80, 'bull_score' => $bull, 'bear_score' => $bear,
        ])->load('capture');
    }

    public function test_scores_a_bullish_signal_correct_when_price_rises_to_close(): void
    {
        $signal = $this->capture('10:00', 100);
        $this->capture('10:30', 101);   // +1% at +30 min
        $this->capture('15:30', 102);   // +2% at close

        $o = (new CommentaryValidation)->outcomeFor($this->snapshot($signal->id, 70, 0));

        $this->assertSame('bull', $o->expectation);
        $this->assertSame(1.0, $o->ret30);
        $this->assertSame(2.0, $o->retClose);
        $this->assertSame('Correct', $o->result);
    }

    public function test_scores_a_bearish_signal_incorrect_when_price_rises(): void
    {
        $signal = $this->capture('10:00', 100);
        $this->capture('15:30', 102); // +2% — wrong for a bearish call

        $o = (new CommentaryValidation)->outcomeFor($this->snapshot($signal->id, 0, 70));

        $this->assertSame('bear', $o->expectation);
        $this->assertSame('Incorrect', $o->result);
    }

    public function test_accuracy_aggregates_scored_outcomes(): void
    {
        $a = $this->capture('10:00', 100);
        $b = $this->capture('11:00', 100);
        $this->capture('15:30', 102); // close +2% for both
        $v = new CommentaryValidation;

        $bull = $v->outcomeFor($this->snapshot($a->id, 70, 0)); // Correct (rose)
        $bear = $v->outcomeFor($this->snapshot($b->id, 0, 70)); // Incorrect (rose)

        $acc = $v->accuracy(collect([$bull, $bear]));
        $this->assertSame(2, $acc['scored']);
        $this->assertSame(1, $acc['correct']);
        $this->assertSame(50, $acc['accuracy']);
    }
}
