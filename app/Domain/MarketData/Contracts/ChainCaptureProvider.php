<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\CapturedChain;

/**
 * One broker's ability to snapshot a full option chain for an underlying (MSC-0 Layer A,
 * per-underlying failover). The capture service tries the configured providers in priority
 * order and persists the first non-failed chain, stamping that provider's `source()` — so a
 * capture is always filled entirely by one provider (clean provenance, internally consistent
 * OI grid). Adding a broker (SmartAPI, Dhan) = implement this + register it; zero capture-loop
 * change.
 */
interface ChainCaptureProvider
{
    /** The warehouse provenance tag written to option_chain_captures.source (e.g. 'kotak'). */
    public function source(): string;

    /**
     * Capture the nearest-expiry chain for one underlying, or null if this provider can't
     * (no instruments / no session). A returned chain may still carry status 'failed'/'partial';
     * the caller treats null or 'failed' as "try the next provider".
     *
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     */
    public function captureChain(array $spec): ?CapturedChain;
}
