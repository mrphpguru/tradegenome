<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One door for refreshing the instrument master across every provider.
 *
 * Before this, each provider had its own path and only SmartAPI was reachable from the UI: the
 * "sync" button dispatched a SmartAPI-only job, Kotak refreshed via a separate CLI command, and
 * Fyers had no importer at all — so the master silently drifted for two of three providers and the
 * page reported success regardless.
 *
 * Each provider is synced INDEPENDENTLY and its result reported separately. One provider being
 * down, unauthenticated or rate-limited must not prevent the others refreshing, and the operator
 * needs to see which one failed rather than a single "sync queued" that means nothing.
 *
 * Adding a provider is a case here plus a source — the point being that when a new API goes live,
 * the master picks it up without touching the UI or the sync contract.
 */
final class ScripMasterSyncService
{
    public const PROVIDERS = ['smartapi', 'kotak', 'fyers'];

    /** Shared with SyncInstrumentMasterJob, which writes the interim running/queued states. */
    public const RESULT_KEY = 'instrument-master:last-sync:';

    public const AUTO_KEY = 'instrument-master:last-auto-sync:';

    public const TRIGGER_AUTO = 'auto';

    public const TRIGGER_MANUAL = 'manual';

    public function __construct(
        private readonly SmartApiScripMasterSource $smartApiSource,
        private readonly ScripMasterImporter $smartApiImporter,
        private readonly KotakScripMasterSource $kotakSource,
        private readonly KotakScripMasterImporter $kotakImporter,
        private readonly FyersScripMasterSource $fyersSource,
        private readonly FyersScripMasterImporter $fyersImporter,
    ) {}

    /**
     * Sync one provider. Never throws — a provider failing is an outcome to report, not an
     * exception to propagate, because the caller is usually syncing several.
     *
     * @return array{provider: string, ok: bool, rows: int, before: int, after: int, seconds: float, message: string}
     */
    public function sync(string $provider, string $trigger = self::TRIGGER_MANUAL): array
    {
        $started = microtime(true);
        $before = $this->rowCount($provider);

        try {
            $rows = match ($provider) {
                'smartapi' => $this->smartApiImporter->import($this->smartApiSource->fetch()),
                'kotak' => $this->syncKotak(),
                'fyers' => $this->fyersImporter->import($this->fyersSource->fetch()),
                default => throw new \InvalidArgumentException("Unknown provider [{$provider}]."),
            };

            $after = $this->rowCount($provider);

            return $this->record([
                'provider' => $provider,
                'ok' => true,
                'rows' => $rows,
                'before' => $before,
                'after' => $after,
                'seconds' => round(microtime(true) - $started, 1),
                'message' => $this->successMessage($provider, $rows, $before, $after),
            ], $trigger);
        } catch (Throwable $e) {
            Log::warning('Instrument master sync failed', ['provider' => $provider, 'error' => $e->getMessage()]);

            return $this->record([
                'provider' => $provider,
                'ok' => false,
                'rows' => 0,
                'before' => $before,
                'after' => $before,
                'seconds' => round(microtime(true) - $started, 1),
                // The provider's own words, trimmed — "Kotak sidecar offline" is actionable in a way
                // that "sync failed" is not.
                'message' => $this->failureMessage($provider, $e),
            ], $trigger);
        }
    }

    /**
     * @param  array<int, string>|null  $providers  null = all
     * @return array<int, array<string, mixed>>
     */
    public function syncAll(?array $providers = null, string $trigger = self::TRIGGER_MANUAL): array
    {
        return array_map(fn (string $p) => $this->sync($p, $trigger), $providers ?? self::PROVIDERS);
    }

    /**
     * The outcome of a provider's last sync, whoever ran it.
     *
     * Recorded HERE rather than in the job, so the scheduler, the CLI and the button all leave the
     * same trace. They used to not: the queued job wrote a cache entry the page read, while
     * `instruments:sync` wrote nothing — so a scheduled refresh left the page claiming the provider
     * had never been synced, which is how two providers drifted for twelve days without anyone
     * noticing.
     *
     * Retained for 30 days because the question this answers is "is the automation still running",
     * and a marker that expires overnight cannot answer it.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function record(array $result, string $trigger): array
    {
        $result += [
            'state' => $result['ok'] ? 'ok' : 'failed',
            'trigger' => $trigger === self::TRIGGER_AUTO ? self::TRIGGER_AUTO : self::TRIGGER_MANUAL,
            'at' => now()->toIso8601String(),
        ];

        Cache::put(self::RESULT_KEY.$result['provider'], $result, now()->addDays(30));

        // A separate marker for the last AUTOMATIC run. Without it a manual click erases the only
        // evidence the schedule is alive, and "someone synced it recently" gets mistaken for
        // "the automation is working".
        if ($result['trigger'] === self::TRIGGER_AUTO) {
            Cache::put(self::AUTO_KEY.$result['provider'], [
                'at' => $result['at'], 'ok' => $result['ok'], 'rows' => $result['rows'],
            ], now()->addDays(30));
        }

        return $result;
    }

    /** @return array{at: ?string, ok: ?bool, rows: ?int}|null */
    public function lastAutomatic(string $provider): ?array
    {
        return Cache::get(self::AUTO_KEY.$provider);
    }

    /**
     * What the master currently holds per provider — the state the page shows when nothing is
     * running, so "never synced" is visibly different from "synced and empty".
     *
     * @return array<string, array{rows: int, last_synced_at: ?CarbonImmutable, exchanges: int}>
     */
    public function status(): array
    {
        $rows = InstrumentMaster::query()
            ->selectRaw('source, COUNT(*) AS rows_count, COUNT(DISTINCT exchange) AS exchanges, MAX(updated_at) AS last_synced_at')
            ->groupBy('source')
            ->get()
            ->keyBy('source');

        $status = [];
        foreach (self::PROVIDERS as $provider) {
            $row = $rows->get($provider);
            $status[$provider] = [
                'rows' => (int) ($row->rows_count ?? 0),
                'exchanges' => (int) ($row->exchanges ?? 0),
                'last_synced_at' => $row?->last_synced_at !== null
                    ? CarbonImmutable::parse($row->last_synced_at)
                    : null,
            ];
        }

        return $status;
    }

    /**
     * Kotak is per-segment: the sidecar returns one CSV URL per segment and each is imported
     * separately, so a single unavailable segment costs that segment rather than the whole sync.
     */
    private function syncKotak(): int
    {
        $segments = (array) config('brokerfeed.kotak.scrip_segments', ['nse_cm', 'nse_fo', 'bse_cm', 'bse_fo', 'mcx_fo']);
        $total = 0;

        foreach ($this->kotakSource->urlsForSegments($segments) as $url) {
            $total += $this->kotakImporter->import($this->kotakSource->rows($url));
        }

        return $total;
    }

    private function rowCount(string $provider): int
    {
        return InstrumentMaster::where('source', $provider)->count();
    }

    private function successMessage(string $provider, int $rows, int $before, int $after): string
    {
        $label = $this->label($provider);
        $delta = $after - $before;

        // The delta is the interesting number: a refresh that adds nothing is normal, one that adds
        // hundreds means contracts listed, and one that adds tens of thousands means a new segment.
        return match (true) {
            $before === 0 => sprintf('%s — first sync: %s instruments imported.', $label, number_format($rows)),
            $delta === 0 => sprintf('%s — up to date: %s instruments refreshed, none new.', $label, number_format($rows)),
            $delta > 0 => sprintf('%s — %s instruments refreshed, %s new.', $label, number_format($rows), number_format($delta)),
            default => sprintf('%s — %s instruments refreshed, %s no longer listed.', $label, number_format($rows), number_format(abs($delta))),
        };
    }

    private function failureMessage(string $provider, Throwable $e): string
    {
        $reason = trim(mb_substr($e->getMessage(), 0, 160));

        return sprintf('%s — sync failed: %s', $this->label($provider), $reason !== '' ? $reason : 'unknown error');
    }

    public function label(string $provider): string
    {
        return match ($provider) {
            'smartapi' => 'SmartAPI',
            'kotak' => 'Kotak Neo',
            'fyers' => 'Fyers',
            default => ucfirst($provider),
        };
    }
}
