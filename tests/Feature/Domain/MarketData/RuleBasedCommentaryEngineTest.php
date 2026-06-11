<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\Commentary\CommentarySnapshotRecorder;
use App\Domain\MarketData\Services\Commentary\RuleBasedCommentaryEngine;
use App\Domain\MarketData\Services\OptionChainMigration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RuleBasedCommentaryEngineTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $atm, array $strikes): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $atm, 'atm_strike' => $atm, 'leg_count' => count($strikes) * 2,
            'status' => 'ok', 'source' => 'kotak',
        ]);
        $c->strikes()->createMany($strikes);

        return $c->load('strikes');
    }

    private function buildView()
    {
        $open = $this->capture('09:15', 100, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 150],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
            ['strike' => 120, 'ce_oi' => 80, 'pe_oi' => 40],
        ]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.07, 'captured_at' => $open->captured_at,
        ]);
        $this->capture('10:00', 110, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 350],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 250],
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
            ['strike' => 120, 'ce_oi' => 400, 'pe_oi' => 40],
        ]);

        return (new OptionChainMigration)->today('TIDX');
    }

    public function test_generates_structured_evidence_based_commentary(): void
    {
        $result = (new RuleBasedCommentaryEngine)->generate($this->buildView());

        $this->assertSame('Range Compression — Bullish Lean', $result->headline);
        $this->assertStringContainsString('ATM shifted +10 points', $result->summary);
        $this->assertSame('Bullish Compression', $result->marketStructure);

        // Evidence bullets
        $this->assertTrue(collect($result->bullets)->contains(fn ($b) => str_contains($b, 'ATM shifted +10')));
        $this->assertTrue(collect($result->bullets)->contains(fn ($b) => str_contains($b, 'Largest CE OI addition at 120')));
        $this->assertTrue(collect($result->bullets)->contains(fn ($b) => str_contains($b, 'PCR')));

        // Bullish lean → opportunity references the support level; deterministic confidence
        $this->assertNotEmpty($result->opportunities);
        $this->assertTrue(collect($result->opportunities)->contains(fn ($o) => str_contains($o, '90')));
        $this->assertSame(80, $result->confidence);
    }

    public function test_recorder_persists_snapshot_idempotently(): void
    {
        $view = $this->buildView();
        $result = (new RuleBasedCommentaryEngine)->generate($view);
        $recorder = new CommentarySnapshotRecorder;

        $recorder->record($view, $result);
        $recorder->record($view, $result); // same capture → no duplicate

        $this->assertSame(1, OptionChainCommentarySnapshot::count());
        $snap = OptionChainCommentarySnapshot::firstOrFail();
        $this->assertSame('TIDX', $snap->instrument);
        $this->assertSame($view->currentCaptureId, $snap->capture_id);
        $this->assertSame($result->headline, $snap->headline);
        $this->assertSame($view->score->bull, $snap->bull_score);
        $this->assertSame(80, $snap->confidence);
    }
}
