<?php

namespace App\Domain\MarketData\Chart\Overlays;

use App\Domain\MarketData\Chart\Contracts\ChartOverlayProvider;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Context\InstrumentContext;

/**
 * The ordered set of overlay providers the chart draws. Sprint 8 registers NONE — the registry
 * ships empty and `collect()` returns `[]`, so the chart is candles-only. Wiring a future overlay
 * is a one-line change in the container (add the provider to this registry's constructor list);
 * nothing else on the chart path changes. See docs/architecture/CHART_ARCHITECTURE.md.
 */
final class ChartOverlayRegistry
{
    /** @param array<int, ChartOverlayProvider> $providers ordered; render order = array order */
    public function __construct(private readonly array $providers = []) {}

    /** @return array<int, ChartOverlayProvider> */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * Every registered overlay's primitives for the context + window, as JSON-ready arrays. Empty
     * sets are dropped so the client only receives layers that actually have something to draw. Each
     * layer is stamped with the provider's declared metadata — `cadence`, `capabilities`,
     * `defaultVisible` — so the client and future modes drive behaviour from data, not per-layer code.
     *
     * @return array<int, array<string, mixed>>
     */
    public function collect(InstrumentContext $context, ChartWindow $window): array
    {
        $out = [];
        foreach ($this->providers as $provider) {
            $set = $provider->collect($context, $window);
            if (! $set->isEmpty()) {
                $out[] = $set->toArray() + [
                    'cadence' => $provider->cadence()->value,
                    'capabilities' => $provider->capabilities()->toArray(),
                    'defaultVisible' => $provider->defaultVisible(),
                ];
            }
        }

        return $out;
    }
}
