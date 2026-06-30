<?php

namespace App\Console\Commands;

use App\Domain\MarketData\DTOs\CaptureAlert;
use App\Domain\MarketData\Services\CaptureWatchdog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Intraday capture watchdog. Run on a short cadence during market hours: if any open market
 * has gone stale on live option-chain capture, it logs the problem and (if a webhook is
 * configured) pushes an alert so a human can react WHILE the session is open — intraday OI
 * can't be backfilled. Always exits success; it's a monitor, not a gate.
 */
class CaptureWatchdogCommand extends Command
{
    protected $signature = 'capture:watchdog';

    protected $description = 'Alert when an open market goes stale on live option-chain capture (intraday, non-backfillable).';

    public function handle(CaptureWatchdog $watchdog): int
    {
        $alerts = $watchdog->check();

        if ($alerts === []) {
            $this->info('Capture healthy — every open market is fresh.');

            return self::SUCCESS;
        }

        foreach ($alerts as $alert) {
            $this->line('  '.$alert->line());
            $context = ['underlying' => $alert->underlying, 'segment' => $alert->segment, 'reason' => $alert->reason, 'age' => $alert->ageMinutes];
            $alert->isCritical()
                ? Log::error('capture-watchdog: '.$alert->line(), $context)
                : Log::warning('capture-watchdog: '.$alert->line(), $context);
        }

        $this->push($alerts);

        return self::SUCCESS;
    }

    /** @param  array<int, CaptureAlert>  $alerts */
    private function push(array $alerts): void
    {
        $url = (string) config('marketdata.capture.watchdog.webhook_url', '');
        if ($url === '') {
            return;
        }

        $hasCritical = array_filter($alerts, fn (CaptureAlert $a) => $a->isCritical()) !== [];
        $head = $hasCritical ? '🔴 Option-chain capture — CRITICAL gap' : '🟡 Option-chain capture — stale';
        $body = $head."\n".implode("\n", array_map(fn (CaptureAlert $a) => $a->line(), $alerts));

        try {
            // `text` + `content` keys keep this Slack- and Discord-webhook compatible.
            Http::timeout(5)->post($url, ['text' => $body, 'content' => $body]);
        } catch (\Throwable $e) {
            Log::warning('capture-watchdog: webhook post failed', ['error' => $e->getMessage()]);
        }
    }
}
