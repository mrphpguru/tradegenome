<?php

namespace Tests\Support\Dataset;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Services\DatasetPrecondition;

/**
 * A stand-in for a future Backtest consumer (Dataset Explorer SSOT proof, Phase 4).
 *
 * It depends on NOTHING except the Dataset context's public surface — the gateway and
 * the precondition. It imports no storage model, no reader, no MD-3 service. There is
 * structurally no other way for it to obtain market data than through DatasetGateway,
 * and the DatasetBoundaryGuard fails the build if a future edit adds a bypassing import.
 * Together: a consumer cannot legally read market data except via the gateway.
 */
final class FakeBacktestConsumer
{
    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly DatasetPrecondition $precondition,
    ) {}

    /** A trivial "backtest": refuse on thin data, else count the bars available — all via the gateway. */
    public function barsAvailable(string $instrument, TimeWindow $window, DataSource $source): int
    {
        if (! $this->precondition->isReady(DatasetKind::Future, $instrument, $window, $source)) {
            return 0;
        }

        return $this->gateway->read(new DatasetQuery(DatasetKind::Future, $instrument, $window, $source))->count();
    }
}
