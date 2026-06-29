<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use Carbon\CarbonImmutable;

/**
 * The automatic repair workflow: for each open gap, re-fetch that day through the provider adapter
 * and re-check. If the day now has data → filled. If the provider returns nothing after
 * `maxAttempts`, the day is marked `unfillable` (the source genuinely lacks it — e.g. SmartAPI's
 * 1-min history-depth limit) so the platform stops retrying forever and can report it honestly.
 */
final class GapRepairer
{
    public function __construct(
        private readonly CandleAcquisitionRegistry $registry,
        private readonly int $maxAttempts = 2,
    ) {}

    /** @return array{attempted:int, filled:int, unfillable:int, still_open:int} */
    public function repair(int $maxGaps = 50): array
    {
        $gaps = DataGap::query()
            ->with('instrument.underlying')
            ->whereIn('status', [DataGap::STATUS_OPEN, DataGap::STATUS_REPAIRING])
            ->orderBy('gap_date')
            ->limit($maxGaps)
            ->get();

        $result = ['attempted' => 0, 'filled' => 0, 'unfillable' => 0, 'still_open' => 0];

        foreach ($gaps as $gap) {
            $granularity = Granularity::tryFrom($gap->timeframe);
            $adapter = $this->registry->for($gap->provider);
            if ($granularity === null || $adapter === null || ! $adapter->supports($gap->instrument, $granularity)) {
                $gap->update(['status' => DataGap::STATUS_UNFILLABLE, 'last_error' => 'no adapter / unsupported']);
                $result['unfillable']++;

                continue;
            }

            $result['attempted']++;
            $gap->update(['status' => DataGap::STATUS_REPAIRING]);

            $day = CarbonImmutable::parse($gap->gap_date);
            $window = new TimeWindow($day->startOfDay(), $day->endOfDay(), $granularity);

            try {
                $adapter->acquire($gap->instrument, $granularity, $window);
            } catch (\Throwable $e) {
                $gap->update(['status' => DataGap::STATUS_OPEN, 'attempts' => $gap->attempts + 1, 'last_error' => substr($e->getMessage(), 0, 500)]);
                $result['still_open']++;

                continue;
            }

            $count = $this->countDay($gap, $granularity, $day);
            $attempts = $gap->attempts + 1;

            // "Filled" = the session now holds (about) its expected bars — so a partial session that
            // re-fetches but is still short is NOT prematurely closed.
            $complete = $gap->expected_bars
                ? $count >= max(1, $gap->expected_bars - GapScanner::COMPLETE_TOLERANCE)
                : $count > 0;

            if ($complete) {
                $gap->update(['status' => DataGap::STATUS_FILLED, 'actual_bars' => $count, 'attempts' => $attempts, 'resolved_at' => CarbonImmutable::now(), 'last_error' => null]);
                $result['filled']++;
            } elseif ($attempts >= $this->maxAttempts) {
                $gap->update(['status' => DataGap::STATUS_UNFILLABLE, 'attempts' => $attempts, 'last_error' => "provider returned no data after {$attempts} attempts"]);
                $result['unfillable']++;
            } else {
                $gap->update(['status' => DataGap::STATUS_OPEN, 'attempts' => $attempts, 'last_error' => 'provider returned no data']);
                $result['still_open']++;
            }
        }

        return $result;
    }

    private function countDay(DataGap $gap, Granularity $granularity, CarbonImmutable $day): int
    {
        $instrument = strtoupper((string) ($gap->instrument->underlying?->symbol ?? $gap->instrument->symbol));

        return MarketCandle::query()
            ->where('instrument', $instrument)
            ->where('granularity', $granularity->value)
            ->whereBetween('ts', [$day->startOfDay(), $day->endOfDay()])
            ->count();
    }
}
