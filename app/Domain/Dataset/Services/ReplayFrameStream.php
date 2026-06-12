<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\ReplayFrame;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use Carbon\CarbonImmutable;

/**
 * Merges several dataset kinds for one instrument/window into a single time-ordered
 * sequence of ReplayFrames (Dataset Explorer context, Phase 4). A **dumb merge** — it
 * reads each kind through the gateway and zips points by timestamp. No analytics, no
 * inference, no signal generation. Any kind the gateway can read is replay-ready by
 * construction; this class never touches storage directly.
 */
final class ReplayFrameStream
{
    public function __construct(private readonly DatasetGateway $gateway) {}

    /**
     * @param  DatasetKind[]  $kinds
     * @return ReplayFrame[]  ordered by timestamp
     */
    public function stream(string $instrument, TimeWindow $window, array $kinds, ?DataSource $source = null): array
    {
        $byTimestamp = [];

        foreach ($kinds as $kind) {
            $series = $this->gateway->read(new DatasetQuery($kind, $instrument, $window, $source));
            foreach ($series->points as $point) {
                $byTimestamp[$point->ts->toIso8601String()][$kind->value] = $point;
            }
        }

        ksort($byTimestamp); // ISO-8601 strings sort chronologically (uniform UTC)

        $frames = [];
        foreach ($byTimestamp as $iso => $byKind) {
            $frames[] = new ReplayFrame(CarbonImmutable::parse($iso), $byKind);
        }

        return $frames;
    }
}
