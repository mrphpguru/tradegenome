<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Support\Collection;
use Throwable;

/**
 * SmartAPI chain-capture provider (MSC-0 Layer A · A2) — the failover source when Kotak is down.
 * SmartAPI instrument rows store the SmartAPI exchange (NFO/MCX/BFO…), so the canonical capture
 * segment is mapped before resolving legs; the persisted capture still carries the canonical
 * segment with `source = 'smartapi'`. OI is exchange-sourced, so it stays continuous with a
 * Kotak-filled series — only the provenance tag changes.
 */
final class SmartApiChainCaptureProvider extends AbstractChainCaptureProvider
{
    /** Canonical capture segment → SmartAPI exchange (how ScripMasterImporter stores them). */
    private const EXCHANGE_MAP = [
        'nse_fo' => 'NFO', 'mcx_fo' => 'MCX', 'bse_fo' => 'BFO', 'nse' => 'NSE', 'bse' => 'BSE',
    ];

    public function __construct(
        private readonly SmartApiQuoteProvider $quoteProvider,
        private readonly SpotReferenceResolver $spot,
    ) {}

    public function source(): string
    {
        return 'smartapi';
    }

    protected function quotes(): MarketQuoteProvider
    {
        return $this->quoteProvider;
    }

    protected function exchangeFor(string $canonicalSegment): string
    {
        return self::EXCHANGE_MAP[$canonicalSegment] ?? strtoupper($canonicalSegment);
    }

    protected function spotResolver(): SpotReferenceResolver
    {
        return $this->spot;
    }

    /**
     * Every chunk of the board asked at once (SmartApiQuoteProvider::quotesForMany), not one after another: on a slow
     * Angel evening (7 Dec 2026, 2-18 s a call) one after another took an MCX run past the minute and lost the next.
     * Same outcome rules as the one-by-one path: nothing came back → throw (the capture fails over to the next
     * broker); some chunks failed → keep what came back (a `partial` board).
     *
     * @param  Collection<int, \App\Domain\MarketData\Models\InstrumentMaster>  $legs
     * @return array<int, \App\Domain\MarketData\DTOs\MarketQuote>
     */
    protected function quoteInChunks(Collection $legs): array
    {
        if (! config('marketdata.capture.smartapi_parallel', true)) {
            return parent::quoteInChunks($legs);
        }
        $chunk = min(SmartApiQuoteProvider::MAX_TOKENS, max(1, (int) config('marketdata.capture.chunk_size', 50)));
        $groups = $legs->chunk($chunk)->map(fn ($c) => $c->values())->values()->all();
        if ($groups === []) {
            return [];
        }

        $map = [];
        $failed = null;
        foreach ($this->quoteProvider->quotesForMany($groups) as $answer) {
            if ($answer instanceof Throwable) {
                report($answer);
                $failed ??= $answer;

                continue;
            }
            $map += $answer;
        }
        if ($map === [] && $failed !== null) {
            throw $failed;
        }

        return $map;
    }
}
