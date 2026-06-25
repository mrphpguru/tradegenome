<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\MarketData\Services\ArchetypeClassifier;
use App\Domain\MarketData\Services\ArchetypeRegistry;
use App\Domain\MarketData\Services\BandResolver;
use App\Domain\MarketData\Services\PrimitiveBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchetypeClassifierTest extends TestCase
{
    use RefreshDatabase;

    private function classifier(): ArchetypeClassifier
    {
        return new ArchetypeClassifier(new ArchetypeRegistry);
    }

    /** Build a PrimitiveSet with neutral (diffuse) defaults, overriding only what a case needs. */
    private function make(array $o = []): PrimitiveSet
    {
        $defaults = [
            'underlying' => 'NIFTY', 'captureId' => 1,
            'capturedAt' => CarbonImmutable::parse('2026-06-12 10:00:00'), 'spot' => 100.0,
            'callWall' => null, 'callWallOi' => null, 'putWall' => null, 'putWallOi' => null,
            'bandLow' => 95.0, 'bandHigh' => 105.0, 'bandCallStrikes' => 4, 'bandPutStrikes' => 4, 'bandReason' => 'target',
            'concentrationCall' => null, 'concentrationPut' => null, 'clarity' => null,
            'spotPos' => null, 'spotOutOfBand' => false,
            'gap' => null, 'gapMoneyness' => null, 'gapTrendIntraday' => null,
            'callWallIntent' => null, 'callWallDeltaOiRel' => null, 'putWallIntent' => null, 'putWallDeltaOiRel' => null,
            'baselinePresent' => false, 'dte' => 30, 'maxPain' => null, 'maxPainDistance' => null, 'pcr' => null,
            'primitivesVersion' => 'pl-v2.0', 'bandConfigVersion' => 'bc-2026-06-25.0', 'reasons' => [],
        ];

        return new PrimitiveSet(...array_merge($defaults, $o));
    }

    public function test_pinned_when_near_expiry_at_max_pain_magnet(): void
    {
        $c = $this->classifier()->classify($this->make([
            'dte' => 1, 'maxPainDistance' => 0.3, 'callWall' => 105.0, 'putWall' => 95.0,
        ]));

        $this->assertSame('pinned', $c->archetypeId);
        $this->assertNull($c->surfaceId);
        $this->assertFalse($c->surfaced);          // pinned is shadow-only in Phase 1
        $this->assertSame(1, $c->matchedOrder);
    }

    public function test_roof_breaking_surfaces_at_resistance_with_covering_tag(): void
    {
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.80, 'callWallIntent' => 'covering', 'callWallDeltaOiRel' => -0.5,
        ]));

        $this->assertSame('roof_breaking', $c->archetypeId);
        $this->assertSame('at_resistance', $c->surfaceId);
        $this->assertTrue($c->surfaced);
        $this->assertContains('covering', $c->tags);
    }

    public function test_shelf_breaking_surfaces_at_support_with_covering_tag(): void
    {
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.20, 'putWallIntent' => 'covering', 'putWallDeltaOiRel' => -0.6,
        ]));

        $this->assertSame('shelf_breaking', $c->archetypeId);
        $this->assertSame('at_support', $c->surfaceId);
        $this->assertContains('covering', $c->tags);
    }

    public function test_resistance_roof_when_defending_above_concentration_floor(): void
    {
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.82, 'callWallIntent' => 'defending', 'concentrationCall' => 0.55, 'clarity' => 0.55,
        ]));

        $this->assertSame('resistance_roof', $c->archetypeId);
        $this->assertSame('at_resistance', $c->surfaceId);
        $this->assertContains('defending', $c->tags);
        $this->assertContains('clarity:sharp', $c->tags);
    }

    public function test_support_shelf_when_defending_above_concentration_floor(): void
    {
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.18, 'putWallIntent' => 'defending', 'concentrationPut' => 0.50, 'clarity' => 0.50,
        ]));

        $this->assertSame('support_shelf', $c->archetypeId);
        $this->assertSame('at_support', $c->surfaceId);
        $this->assertContains('defending', $c->tags);
    }

    public function test_resistance_roof_falls_through_to_diffuse_when_concentration_too_low(): void
    {
        // At resistance, defending, but smeared OI below the clarity floor → not a sharp roof.
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.82, 'callWallIntent' => 'defending', 'concentrationCall' => 0.20, 'clarity' => 0.20,
        ]));

        $this->assertSame('diffuse', $c->archetypeId);
        $this->assertContains('clarity:smeared', $c->tags);
    }

    public function test_compression_is_classified_but_shadow_only(): void
    {
        $c = $this->classifier()->classify($this->make([
            'callWall' => 105.0, 'putWall' => 95.0, 'spotPos' => 0.50, 'gapTrendIntraday' => 'narrow',
        ]));

        $this->assertSame('compression', $c->archetypeId);
        $this->assertSame('compression', $c->surfaceId);
        $this->assertFalse($c->surfaced);          // shadow until ≥20 sessions
        $this->assertSame(6, $c->matchedOrder);
    }

    public function test_expansion_is_registered_but_unreachable_in_phase_1(): void
    {
        // Expansion needs multi-session migration; its condition is always false in Phase 1.
        $ids = array_map(fn ($d) => $d->id, (new ArchetypeRegistry)->definitions());
        $this->assertContains('expansion', $ids);

        // A board that "looks" like drift still cannot classify as expansion.
        $c = $this->classifier()->classify($this->make([
            'callWall' => 110.0, 'putWall' => 96.0, 'spotPos' => 0.55, 'gapTrendIntraday' => 'widen',
        ]));
        $this->assertNotSame('expansion', $c->archetypeId);
    }

    public function test_diffuse_is_the_terminal_fallback_for_an_empty_board(): void
    {
        $c = $this->classifier()->classify($this->make());

        $this->assertSame('diffuse', $c->archetypeId);
        $this->assertSame('diffuse', $c->surfaceId);
        $this->assertTrue($c->surfaced);
        $this->assertSame(8, $c->matchedOrder);
        $this->assertStringContainsString('no cascade rule matched', $c->classificationReason);
    }

    public function test_null_experimental_primitives_do_not_break_classification(): void
    {
        // gapTrendIntraday null (intraday proxy unavailable), no walls — still resolves cleanly.
        $c = $this->classifier()->classify($this->make([
            'spotPos' => 0.50, 'gapTrendIntraday' => null, 'dte' => null,
        ]));

        $this->assertSame('diffuse', $c->archetypeId);
        $this->assertContains('clarity:none', $c->tags);
    }

    public function test_classification_is_deterministic_and_carries_all_versions(): void
    {
        $p = $this->make(['spotPos' => 0.80, 'callWallIntent' => 'covering']);

        $a = $this->classifier()->classify($p);
        $b = $this->classifier()->classify($p);

        $this->assertSame($a->toArray(), $b->toArray());
        $this->assertSame('reg-v1', $a->registryVersion);
        $this->assertSame('th-2026-06-25.0', $a->thresholdsVersion);
        $this->assertSame('pl-v2.0', $a->primitivesVersion);
        $this->assertSame('bc-2026-06-25.0', $a->bandConfigVersion);
        $this->assertSame('roof_breaking', $a->matchedRule);
    }

    public function test_reclassification_echoes_the_primitive_sets_own_version_stamps(): void
    {
        // A capture built under older primitive formulas re-classifies under today's registry,
        // and the result records the inputs' provenance — the historical-reproducibility path.
        $p = $this->make(['spotPos' => 0.80, 'callWallIntent' => 'covering', 'primitivesVersion' => 'pl-v1.9', 'bandConfigVersion' => 'bc-2026-05-01.0']);

        $c = $this->classifier()->classify($p);

        $this->assertSame('pl-v1.9', $c->primitivesVersion);
        $this->assertSame('bc-2026-05-01.0', $c->bandConfigVersion);
        $this->assertSame('reg-v1', $c->registryVersion);
    }

    public function test_end_to_end_dense_board_at_resistance_classifies_via_builder(): void
    {
        // WS2 → WS3 integration: opening capture + frozen baseline → midday capture →
        // PrimitiveBuilder → classifier. The call wall built OI through the day (defending),
        // so the at-resistance board resolves to resistance_roof (surfaces as at_resistance).
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');
        $expiry = $day->addDays(3)->toDateString();

        $board = function (int $callWallOi) {
            $strikes = [];
            for ($k = 23000; $k <= 24400; $k += 50) {
                $strikes[$k] = [200, 200];
            }
            $strikes[23750] = [$callWallOi, 200];   // call wall just above spot 23700
            $strikes[23000] = [200, 9000];          // distant put wall → spot sits high in channel

            return $strikes;
        };

        $write = function (CarbonImmutable $at, array $strikes) use ($expiry) {
            $cap = OptionChainCapture::create([
                'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => $expiry,
                'captured_at' => $at, 'future_ref' => 23700, 'future_oi' => 0, 'atm_strike' => 23700,
                'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
            ]);
            foreach ($strikes as $strike => [$ce, $pe]) {
                OptionChainStrike::create([
                    'capture_id' => $cap->id, 'strike' => (float) $strike,
                    'ce_oi' => $ce, 'ce_ltp' => 0, 'ce_volume' => 0, 'pe_oi' => $pe, 'pe_ltp' => 0, 'pe_volume' => 0,
                ]);
            }

            return $cap->load('strikes');
        };

        $open = $write($day->setTime(9, 15), $board(3000));
        \App\Domain\MarketData\Models\OptionChainDailyBaseline::create([
            'instrument' => 'NIFTY', 'trade_date' => $day->toDateString(), 'capture_id' => $open->id,
            'opening_spot' => 23700, 'opening_atm' => 23700, 'opening_pcr' => 1.0, 'captured_at' => $day->setTime(9, 15),
        ]);

        $now = $write($day->setTime(12, 0), $board(9000));  // call wall OI +200% → defending
        $baseline = \App\Domain\MarketData\Models\OptionChainDailyBaseline::with('capture.strikes')->first();

        $primitives = (new PrimitiveBuilder(new BandResolver))->build($now, $baseline);
        $c = $this->classifier()->classify($primitives);

        $this->assertGreaterThanOrEqual(0.75, $primitives->spotPos);  // spot is in the resistance zone
        $this->assertSame('defending', $primitives->callWallIntent);
        $this->assertSame('resistance_roof', $c->archetypeId);
        $this->assertSame('at_resistance', $c->surfaceId);
    }
}
