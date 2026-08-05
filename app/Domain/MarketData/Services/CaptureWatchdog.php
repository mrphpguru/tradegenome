<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\DTOs\CaptureAlert;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Intraday continuity guard for live option-chain capture. For each tracked underlying whose
 * market is open RIGHT NOW, it checks how fresh the latest live board is and raises a
 * {@see CaptureAlert} when a feed has gone stale / failed — the point being to catch the gap
 * while the session is still open, because intraday OI is non-backfillable. MCX segments are
 * treated as critical (no EOD bhavcopy net) with a tighter staleness threshold. Derive-on-read.
 */
final class CaptureWatchdog
{
    public function __construct(
        private readonly MarketSession $session,
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /** @return array<int, CaptureAlert> */
    public function check(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $cfg = (array) config('marketdata.capture.watchdog', []);
        $criticalSegments = (array) ($cfg['critical_segments'] ?? ['mcx_fo']);
        $staleMin = (int) ($cfg['stale_after_minutes'] ?? 3);
        $criticalStaleMin = (int) ($cfg['critical_stale_after_minutes'] ?? 2);

        $alerts = [];
        foreach ($this->collection->optionChainSpecs() as $spec) {
            if (! $this->session->isOpen($spec['session'], $now)) {
                continue;
            }

            $critical = in_array($spec['opt'], $criticalSegments, true);
            $threshold = $critical ? $criticalStaleMin : $staleMin;

            // Too early in the session to expect a board yet → don't false-alarm at the bell.
            $sinceOpen = $this->session->minutesSinceOpen($spec['session'], $now);
            if ($sinceOpen !== null && $sinceOpen < $threshold) {
                continue;
            }

            $alert = $this->evaluate($spec, $critical ? 'critical' : 'warning', $threshold, $now);
            if ($alert !== null) {
                $alerts[] = $alert;
            }
        }

        return $alerts;
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     */
    private function evaluate(array $spec, string $severity, int $threshold, CarbonImmutable $now): ?CaptureAlert
    {
        $last = OptionChainCapture::query()
            ->where('underlying', $spec['name'])
            ->where('source', '!=', 'bhavcopy')   // any LIVE provider counts (kotak | smartapi)
            ->latest('captured_at')
            ->first(['captured_at', 'status']);

        if ($last === null) {
            return new CaptureAlert($spec['name'], $spec['opt'], $severity, 'no_capture', null, null);
        }

        $age = (int) abs(round(CarbonImmutable::parse($last->captured_at)->diffInMinutes($now)));

        if ($last->status === 'failed') {
            return new CaptureAlert($spec['name'], $spec['opt'], $severity, 'failed', $age, 'failed');
        }

        if ($age > $threshold) {
            return new CaptureAlert($spec['name'], $spec['opt'], $severity, 'stale', $age, $last->status);
        }

        return null;
    }
}
