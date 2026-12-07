<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use Illuminate\Console\Command;

/**
 * MD-2 forward capture. Snapshots the full nearest-expiry option chain for each
 * configured underlying whose market is open, via the live Kotak feed. Scheduled
 * every 5 min; needs a live broker session. --force ignores the market-hours gate.
 *
 * Self-healing: the Kotak sidecar session lapses daily and can drop mid-session, so
 * if it's down at capture time this re-establishes it (hands-off when
 * KOTAK_TOTP_SECRET is set) rather than skipping — a dropped session then costs at
 * most one cycle, not an all-day gap. Live data is snapshot-only (no historical
 * backfill), so every skipped cycle is data lost for good.
 */
class CaptureOptionChainsCommand extends Command
{
    protected $signature = 'market:capture-chains
        {--force : Ignore the market-hours gate}
        {--session= : Restrict to one session key (e.g. nse|mcx); default captures all}
        {--provider= : Prefer this provider (kotak|smartapi) for this run; the other stays as failover}
        {--only : Capture with the --provider broker only, no failover (a spare copy, doc 18)}
        {--front-only : The front expiry only (a spare copy)}
        {--delay=0 : Seconds to wait before starting (runs sharing one broker account start apart, never in the same second)}
        {--part= : Only part k of n of the session\'s underlyings, as "k/n" (a slow session split over parallel runs)}';

    protected $description = 'Capture full option-chain OI snapshots for the tracked underlyings (MD-2).';

    public function handle(OptionChainCaptureService $service, BrokerSessionProvider $sessions): int
    {
        if (! config('marketdata.capture.enabled') && ! $this->option('force')) {
            $this->warn('Capture disabled (MARKETDATA_CAPTURE_ENABLED=false). Use --force to run anyway.');

            return self::SUCCESS;
        }

        // Two runs on one broker account starting in the same second trip its rate limit (Kotak "too many request
        // received", SmartAPI login 403) and lose that minute (T40, 23 Nov): the schedule starts the second run a few
        // seconds later.
        $delay = max(0, min(30, (int) $this->option('delay')));
        if ($delay > 0) {
            sleep($delay);
        }

        // Capture is global reference data; any connected session can read quotes.
        // A spare copy from another broker must not depend on the Kotak session (it is wanted most when Kotak is down).
        $needsKotak = ! $this->option('only') || in_array($this->option('provider'), [null, '', 'kotak'], true);
        if ($needsKotak && ! $sessions->isConnected(auth()->id() ?? 0) && ! $this->reconnect($sessions)) {
            $this->error('No live broker session and reconnect failed — skipping capture.');

            return self::FAILURE;
        }

        $results = $service->captureAll(
            (bool) $this->option('force'),
            $this->option('session') ?: null,
            $this->option('provider') ?: null,
            (bool) $this->option('only'),
            (bool) $this->option('front-only'),
            $this->part(),
        );

        if ($results === []) {
            $this->info('No markets open — nothing captured.');

            return self::SUCCESS;
        }

        foreach ($results as $r) {
            $this->line(sprintf(
                '  %-12s %-11s %-8s legs=%d strikes=%d src=%s',
                $r['underlying'], $r['expiry'] ?? '—', $r['status'], $r['legs'], $r['strikes'], $r['source'] ?? '—',
            ));
        }

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int}|null [k, n] from --part=k/n */
    private function part(): ?array
    {
        if (! preg_match('#^(\d+)/(\d+)$#', (string) $this->option('part'), $m) || (int) $m[2] < 1
            || (int) $m[1] < 1 || (int) $m[1] > (int) $m[2]) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /**
     * Try to re-establish a Kotak session in place. Only the Kotak feed self-heals
     * this way (the live session lives in the sidecar); other providers just report
     * disconnected. Returns true if a session is live afterward.
     */
    private function reconnect(BrokerSessionProvider $sessions): bool
    {
        if (config('brokerfeed.default') !== 'kotakneo') {
            return false;
        }

        $this->warn('No live broker session — attempting reconnect…');

        try {
            app(KotakNeoConnector::class)->connect(userId: auth()->id());
        } catch (\Throwable $e) {
            $this->error('Reconnect failed: '.$e->getMessage());

            return false;
        }

        return $sessions->isConnected(auth()->id() ?? 0);
    }
}
