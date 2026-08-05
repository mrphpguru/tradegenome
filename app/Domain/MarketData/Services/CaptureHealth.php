<?php

namespace App\Domain\MarketData\Services;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Health of the forward (Kotak) option-chain capture — shared by the CLI health
 * check and the admin monitor page. Reports the last capture per underlying, its
 * freshness vs the cadence, and whether each market is open right now.
 */
final class CaptureHealth
{
    /** Captures run every 5 min; an open market with nothing fresher than this is stale. */
    public const STALE_MINUTES = 12;

    public function __construct(
        private readonly MarketSession $session,
        private readonly BrokerSessionProvider $sessions,
        private readonly ChainCaptureProviderRegistry $providers,
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /**
     * @return array{connected: bool, healthy: bool, asOf: CarbonImmutable, rows: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $connected = false;
        try {
            $connected = $this->sessions->isConnected(0);
        } catch (\Throwable) {
            // treated as disconnected
        }

        $problems = ! $connected;
        $rows = [];

        foreach ($this->collection->optionChainSpecs() as $spec) {
            $last = OptionChainCapture::query()
                ->where('underlying', $spec['name'])->whereIn('source', $this->providers->sources())
                ->withCount('strikes')->latest('captured_at')->first();

            $open = $this->session->isOpen($spec['session']);
            $age = $last ? (int) abs(round($last->captured_at->diffInMinutes(now()))) : null;
            $stale = $open && ($last === null || $age > self::STALE_MINUTES);
            $problems = $problems || $stale;

            $rows[] = [
                'name' => $spec['name'],
                'segment' => $spec['opt'],
                'open' => $open,
                'lastAt' => $last ? CarbonImmutable::parse($last->captured_at)->timezone('Asia/Kolkata') : null,
                'age' => $age,
                'status' => $last->status ?? null,
                'strikes' => $last->strikes_count ?? 0,
                'stale' => $stale,
            ];
        }

        return [
            'connected' => $connected,
            'healthy' => ! $problems,
            'asOf' => CarbonImmutable::now()->timezone('Asia/Kolkata'),
            'rows' => $rows,
        ];
    }
}
