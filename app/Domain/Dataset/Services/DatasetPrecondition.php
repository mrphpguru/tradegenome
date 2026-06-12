<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\PreconditionResult;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;

/**
 * Answers ONE question for a consumer (Backtest/Replay): "do we have enough data over
 * this window to proceed?" (Dataset Explorer context, Phase 4). It reads coverage
 * through the gateway only. It never decides whether a strategy is valid, sized, or
 * good — that is the consumer's business, not the data layer's.
 */
final class DatasetPrecondition
{
    public function __construct(private readonly DatasetGateway $gateway) {}

    public function evaluate(
        DatasetKind $kind,
        string $instrument,
        TimeWindow $window,
        DataSource $source,
        float $minCompleteness = DatasetGateway::DEFAULT_MIN_COMPLETENESS,
    ): PreconditionResult {
        $coverage = $this->gateway->coverage(
            new DatasetId($kind, $instrument, $source, $window->granularity),
            $window,
        );

        if ($coverage->isEmpty()) {
            return new PreconditionResult(false, 0.0, 'no data for this dataset/window');
        }

        if ($coverage->completeness < $minCompleteness) {
            return new PreconditionResult(
                false,
                $coverage->completeness,
                sprintf('coverage %.2f%% is below the %.2f%% floor', $coverage->completeness, $minCompleteness),
            );
        }

        return new PreconditionResult(true, $coverage->completeness, 'sufficient');
    }

    public function isReady(
        DatasetKind $kind,
        string $instrument,
        TimeWindow $window,
        DataSource $source,
        float $minCompleteness = DatasetGateway::DEFAULT_MIN_COMPLETENESS,
    ): bool {
        return $this->evaluate($kind, $instrument, $window, $source, $minCompleteness)->ready;
    }
}
