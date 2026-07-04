<?php

namespace App\Domain\MarketData\Structure;

use App\Domain\Engine\Contracts\Engine;
use App\Domain\Engine\EngineManifest;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Strategy\Schema\StructureSmcConditionSchema;

/**
 * Price Structure as Engine #1 on the platform (docs/engine-platform/03_CONFORMANCE.md). This is the
 * *extraction* — it declares what the Price Structure engine already is, deriving its fact types and
 * published conditions from the live components (FactType, the condition schema). It changes NO
 * behaviour: detection, the store, the query engine, the Strategy Builder and the backtester keep
 * running exactly as before (Platform Stability Rule 18). This class only makes the engine
 * discoverable and self-describing.
 */
final class PriceStructureEngine implements Engine
{
    public function __construct(private readonly StructureSmcConditionSchema $conditions) {}

    public function namespace(): string
    {
        return 'price';
    }

    public function manifest(): EngineManifest
    {
        return new EngineManifest(
            namespace: 'price',
            name: 'Price Structure',
            input: 'market candles (OHLC)',
            atom: 'bar',
            cadence: 'timeframe (m1…d1)',
            scopeKey: ['symbol', 'timeframe'],
            layers: ['swing', 'structure', 'liquidity', 'imbalance', 'orderflow'],
            factTypes: array_map(fn (FactType $t) => $t->value, FactType::cases()),
            detectors: ['SwingDetector', 'StructureDetector', 'FvgDetector', 'FvgFillDetector', 'OrderBlockDetector', 'OrderBlockLifecycleDetector'],
            versionAxes: ['detector', 'params', 'schema'],
            storePartition: '(symbol, timeframe)',
            publishedConditions: array_map(fn ($c) => 'Price.'.$c['type'], $this->conditions->conditions()),
        );
    }
}
