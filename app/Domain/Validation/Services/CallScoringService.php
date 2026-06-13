<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Contracts\CallScorer;
use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\Models\InfluencerCall;
use App\Domain\Validation\ValueObjects\CallSpec;
use Carbon\CarbonImmutable;

/**
 * Mode-B application service (Validation context): given a stored InfluencerCall and a
 * scoring window, it reads the forward candles **through DatasetGateway only** and hands
 * them to the (pure) CallScorer to produce a CallOutcome. The window is configurable
 * (in days) so intraday/swing/positional calls aren't forced onto one horizon. It owns no
 * market data and persists nothing — outcomes are derived on read.
 */
final class CallScoringService
{
    /** MCX futures read the continuous front-month series; indices read spot. */
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly CallScorer $scorer,
    ) {}

    public function scoreCall(InfluencerCall $call, int $windowDays, ?Granularity $granularity = null): CallOutcome
    {
        $granularity ??= Granularity::D1;
        $calledAt = CarbonImmutable::parse($call->called_at);

        $window = new TimeWindow($calledAt, $calledAt->addDays($windowDays), $granularity);

        $series = $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: strtoupper($call->instrument),
            window: $window,
            source: DataSource::SmartApiHistorical,
            contractExpiry: $this->contractExpiry($call->instrument),
        ));

        return $this->scorer->score($this->spec($call, $calledAt), $series->points);
    }

    private function spec(InfluencerCall $call, CarbonImmutable $calledAt): CallSpec
    {
        return new CallSpec(
            instrument: strtoupper($call->instrument),
            direction: $call->direction,
            calledAt: $calledAt,
            timeframe: (string) $call->timeframe,
            entryZone: $call->entry_zone !== null ? (float) $call->entry_zone : null,
            target: $call->target !== null ? (float) $call->target : null,
            stop: $call->stop !== null ? (float) $call->stop : null,
            sourceUrl: $call->source_url,
        );
    }

    private function contractExpiry(string $instrument): string
    {
        return in_array(strtoupper($instrument), self::MCX_FUTURES, true) ? 'front' : '';
    }
}
