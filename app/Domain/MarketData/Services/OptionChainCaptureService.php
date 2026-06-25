<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes one option-chain snapshot per underlying (MD-2 forward capture). Provider-agnostic
 * since MSC-0 Layer A: it tries the configured chain-capture providers in priority order and
 * persists the first non-failed chain, stamping that provider's source — so a capture survives
 * one provider being down (per-underlying failover, one source per capture). Idempotent within
 * a capture instant via the unique key. The folding/quoting lives in each ChainCaptureProvider.
 */
final class OptionChainCaptureService
{
    public function __construct(
        private readonly ChainCaptureProviderRegistry $providers,
        private readonly MarketSession $session,
        private readonly DailyBaselineRecorder $baseline,
    ) {}

    /**
     * Capture every configured underlying whose market is open.
     *
     * @return array<int, array{underlying: string, status: string, legs: int, strikes: int, source: ?string}>
     */
    public function captureAll(bool $force = false): array
    {
        $results = [];
        foreach (config('marketdata.capture.underlyings', []) as $spec) {
            if (! $force && ! $this->session->isOpen($spec['session'])) {
                continue;
            }
            $results[] = $this->captureUnderlying($spec);
        }

        return $results;
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     * @return array{underlying: string, status: string, legs: int, strikes: int, source: ?string}
     */
    public function captureUnderlying(array $spec): array
    {
        $name = $spec['name'];

        foreach ($this->providers->ordered() as $provider) {
            $chain = $provider->captureChain($spec);
            if ($chain === null || $chain->failed()) {
                continue;   // this provider can't fill it — fail over to the next
            }

            $capture = $this->persist($chain, $provider->source());
            // Freeze today's immutable baseline from the first OK capture of the session.
            $this->baseline->ensure($capture->load('strikes'));

            return [
                'underlying' => $name, 'status' => $chain->status,
                'legs' => $chain->quotedLegs, 'strikes' => count($chain->rows),
                'source' => $provider->source(),
            ];
        }

        return ['underlying' => $name, 'status' => 'failed', 'legs' => 0, 'strikes' => 0, 'source' => null];
    }

    private function persist(CapturedChain $chain, string $source): OptionChainCapture
    {
        return DB::transaction(function () use ($chain, $source) {
            $capture = OptionChainCapture::create([
                'underlying' => $chain->underlying, 'exchange' => $chain->segment, 'expiry_date' => $chain->expiry,
                'captured_at' => CarbonImmutable::now(), 'future_ref' => $chain->futureRef, 'future_oi' => $chain->futureOi,
                'atm_strike' => $chain->atm, 'leg_count' => $chain->quotedLegs, 'status' => $chain->status, 'source' => $source,
            ]);

            $capture->strikes()->createMany($chain->rows);

            return $capture;
        });
    }
}
