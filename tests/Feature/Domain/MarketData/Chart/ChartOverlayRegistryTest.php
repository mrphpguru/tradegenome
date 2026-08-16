<?php

namespace Tests\Feature\Domain\MarketData\Chart;

use App\Domain\MarketData\Chart\Contracts\ChartOverlayProvider;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\ChartOverlayRegistry;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayLine;
use App\Domain\MarketData\Context\InstrumentContext;
use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Proves the overlay extension point: registering ONE provider makes its primitives appear in the
 * chart payload, with no change to the chart path. This is the Sprint 8 seam that every future
 * overlay (Price Structure, Liquidity, Option Walls, …) plugs into.
 */
class ChartOverlayRegistryTest extends TestCase
{
    private function context(): InstrumentContext
    {
        return new InstrumentContext('NIFTY', '2026-07-24', '2026-07-22', CarbonImmutable::now(), 1, CarbonImmutable::now());
    }

    private function window(): ChartWindow
    {
        return new ChartWindow('NIFTY', Timeframe::M5, CarbonImmutable::now()->subDay(), CarbonImmutable::now(), 1000);
    }

    public function test_empty_registry_yields_no_overlays(): void
    {
        $this->assertSame([], (new ChartOverlayRegistry)->collect($this->context(), $this->window()));
    }

    public function test_a_registered_provider_contributes_its_primitives(): void
    {
        $provider = new class implements ChartOverlayProvider
        {
            public function key(): string
            {
                return 'call-wall';
            }

            public function title(): string
            {
                return 'Call Wall';
            }

            public function defaultVisible(): bool
            {
                return true;
            }

            public function cadence(): OverlayCadence
            {
                return OverlayCadence::PerCapture;
            }

            public function capabilities(): OverlayCapabilities
            {
                return new OverlayCapabilities(supportsInteraction: true, supportsLive: true);
            }

            public function collect(InstrumentContext $context, ChartWindow $window): OverlaySet
            {
                return new OverlaySet('call-wall', 'Call Wall', true, lines: [
                    new OverlayLine(24200.0, 'Call wall', '#dc2626', 'dashed', id: 'call-wall', meta: ['oi' => 100]),
                ]);
            }
        };

        $out = (new ChartOverlayRegistry([$provider]))->collect($this->context(), $this->window());

        $this->assertCount(1, $out);
        $this->assertSame('call-wall', $out[0]['key']);
        $this->assertSame(24200.0, $out[0]['lines'][0]['price']);
        $this->assertSame('dashed', $out[0]['lines'][0]['style']);

        // Sprint 9: the primitive carries identity + meta, and the registry stamps the provider's
        // declared cadence + capabilities + defaultVisible onto the layer.
        $this->assertSame('call-wall', $out[0]['lines'][0]['id']);
        $this->assertSame(['oi' => 100], $out[0]['lines'][0]['meta']);
        $this->assertSame('per_capture', $out[0]['cadence']);
        $this->assertTrue($out[0]['capabilities']['supportsInteraction']);
        $this->assertTrue($out[0]['defaultVisible']);
    }

    public function test_empty_overlay_sets_are_dropped(): void
    {
        $provider = new class implements ChartOverlayProvider
        {
            public function key(): string
            {
                return 'nothing';
            }

            public function title(): string
            {
                return 'Nothing';
            }

            public function defaultVisible(): bool
            {
                return true;
            }

            public function cadence(): OverlayCadence
            {
                return OverlayCadence::Static;
            }

            public function capabilities(): OverlayCapabilities
            {
                return new OverlayCapabilities;
            }

            public function collect(InstrumentContext $context, ChartWindow $window): OverlaySet
            {
                return new OverlaySet('nothing', 'Nothing'); // no primitives
            }
        };

        $this->assertSame([], (new ChartOverlayRegistry([$provider]))->collect($this->context(), $this->window()));
    }
}
