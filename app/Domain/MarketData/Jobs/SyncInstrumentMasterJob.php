<?php

namespace App\Domain\MarketData\Jobs;

use App\Domain\MarketData\Services\ScripMasterSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Queued instrument-master refresh. The masters are large (SmartAPI ~176k rows, Kotak ~235k, the
 * five Fyers segments ~130 MB of JSON), so the admin UI dispatches this rather than blocking a web
 * request.
 *
 * This previously synced SmartAPI ONLY, which is why the master silently drifted for Kotak — which
 * refreshed through a separate CLI command — and held no Fyers rows at all, while the page reported
 * success either way. It now takes the provider explicitly.
 *
 * The outcome is cached because a queued job cannot return anything to the request that dispatched
 * it, and "sync queued" that never reports a result is exactly how a broken provider stays
 * invisible.
 */
class SyncInstrumentMasterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    /**
     * Where the UI looks for the outcome of a provider's most recent run.
     *
     * Aliases the service's constant rather than repeating the string: the service now writes the
     * durable outcome, this job writes only the interim queued/running states, and two literals
     * drifting apart would leave the page reading a key nobody writes.
     */
    public const RESULT_KEY = ScripMasterSyncService::RESULT_KEY;

    public function __construct(
        public readonly string $provider,
        public readonly string $trigger = ScripMasterSyncService::TRIGGER_MANUAL,
    ) {}

    public function handle(ScripMasterSyncService $sync): void
    {
        Cache::put(self::RESULT_KEY.$this->provider, [
            'state' => 'running',
            'message' => $sync->label($this->provider).' — sync running…',
            'at' => now()->toIso8601String(),
        ], now()->addHour());

        // The service records the durable outcome (and the separate automatic-run marker), so this
        // job no longer writes it — a second write here would overwrite a 30-day record with a
        // shorter-lived copy and quietly shorten the automation's audit trail.
        $sync->sync($this->provider, $this->trigger);
    }

    /** A job that dies (timeout, worker restart) must not leave the page showing "running" forever. */
    public function failed(Throwable $e): void
    {
        Cache::put(self::RESULT_KEY.$this->provider, [
            'state' => 'failed',
            'ok' => false,
            'message' => 'Sync job failed: '.mb_substr($e->getMessage(), 0, 160),
            'at' => now()->toIso8601String(),
        ], now()->addDay());
    }
}
