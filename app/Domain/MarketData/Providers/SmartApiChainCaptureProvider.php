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

    /** The leg chunks' answers, asked in the same round as the future by atmReference(); used once by quoteInChunks(). */
    private ?array $prefetched = null;

    /**
     * Full board (no ATM band): the future AND every leg chunk in one parallel round, so a slow Angel costs one wait
     * per chain, not two (7 Dec 2026: six MCX chains × two slow rounds still ran past the minute). A banded board
     * needs the ATM before it knows its legs, so it keeps the two rounds.
     */
    protected function atmReference(array $spec, Collection $legs): array
    {
        $this->prefetched = null;
        if (! config('marketdata.capture.smartapi_parallel', true) || ($spec['strike_scope']['strike_mode'] ?? null) === 'atm_band') {
            return parent::atmReference($spec, $legs);
        }
        $future = $this->frontFuture($spec);
        if ($future === null) {
            return [null, null, null, null, null, null];
        }
        $answers = $this->quoteProvider->quotesForMany([collect([$future]), ...$this->chunksOf($legs)]);
        $first = array_shift($answers);
        $this->prefetched = ['legs' => self::idsOf($legs), 'answers' => $answers];

        return $this->atmFrom(is_array($first) ? ($first[$future->id] ?? null) : null, $legs);
    }

    /** @return list<Collection> */
    private function chunksOf(Collection $legs): array
    {
        $chunk = min(SmartApiQuoteProvider::MAX_TOKENS, max(1, (int) config('marketdata.capture.chunk_size', 50)));

        return $legs->chunk($chunk)->map(fn ($c) => $c->values())->values()->all();
    }

    private static function idsOf(Collection $legs): string
    {
        return $legs->pluck('id')->implode(',');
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
        $pre = $this->prefetched;
        $this->prefetched = null;
        if ($pre !== null && $pre['legs'] === self::idsOf($legs)) {
            $answers = $pre['answers'];
        } else {
            $groups = $this->chunksOf($legs);
            if ($groups === []) {
                return [];
            }
            $answers = $this->quoteProvider->quotesForMany($groups);
        }

        $map = [];
        $failed = null;
        foreach ($answers as $answer) {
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
