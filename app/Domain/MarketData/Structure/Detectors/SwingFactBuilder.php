<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\DTOs\Swing;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Enums\SwingKind;
use App\Domain\MarketData\Structure\Identity\FactId;

/**
 * Turns Layer-1 swing geometry (SwingDetector output) into fact envelopes (docs/smc-engine-clasic/09).
 * Keeps the pure fractal geometry (SwingDetector) separate from the fact-emission concern: this maps
 * each Swing to a `swing.high`/`swing.low` fact with a deterministic id, a `level` price ref, and the
 * scope/strength as attributes. Swings are directionless (Neutral).
 */
final class SwingFactBuilder
{
    /**
     * @param  Swing[]  $swings
     * @return Fact[]
     */
    public function build(array $swings, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.swing');
        $detectorVersion = (string) $cfg['version'];
        $paramsVersion = (string) $cfg['params_version'];
        $schemaVersion = (string) config('structure.schema_version');

        $facts = [];
        foreach ($swings as $swing) {
            $type = $swing->kind === SwingKind::High ? FactType::SwingHigh : FactType::SwingLow;
            $priceRef = PriceRef::level($swing->price);

            $factId = FactId::for(
                $type, $symbol, $timeframe, $swing->barIndex,
                Direction::Neutral, $priceRef, $detectorVersion, $paramsVersion,
            );

            $facts[] = new Fact(
                factId: $factId,
                factType: $type,
                symbol: $symbol,
                timeframe: $timeframe,
                formedAtIndex: $swing->barIndex,
                formedAtTs: $swing->ts,
                confirmedAtIndex: $swing->confirmedAtIndex,
                confirmedAtTs: null,
                direction: Direction::Neutral,
                priceRef: $priceRef,
                attributes: ['scope' => $swing->scope->value, 'strength' => $swing->strength],
                detector: 'swing',
                detectorVersion: $detectorVersion,
                paramsVersion: $paramsVersion,
                schemaVersion: $schemaVersion,
                derivationRunId: $derivationRunId,
            );
        }

        return $facts;
    }
}
