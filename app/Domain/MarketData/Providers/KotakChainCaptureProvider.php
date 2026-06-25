<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Kotak Neo chain-capture provider (MSC-0 Layer A). Resolves the nearest-expiry chain from the
 * Kotak scrip master and batch-quotes every CE/PE leg through the live Kotak quote seam — the
 * exact logic the capture service used inline before the provider seam existed, so behaviour is
 * unchanged and captures keep `source = 'kotak'` (the value CaptureHealth / completeness query).
 */
final class KotakChainCaptureProvider implements ChainCaptureProvider
{
    public function __construct(private readonly KotakQuoteProvider $quotes) {}

    public function source(): string
    {
        return 'kotak';
    }

    public function captureChain(array $spec): ?CapturedChain
    {
        $name = $spec['name'];
        $segment = $spec['opt'];

        $expiry = $this->nearestExpiry($name, $segment);
        if ($expiry === null) {
            return null;
        }

        $legs = InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $segment)->where('name', $name)
            ->whereIn('option_type', ['CE', 'PE'])->whereDate('expiry_date', $expiry)
            ->whereNotNull('strike_price')->get();

        [$futureRef, $futureOi, $atm] = $this->atmReference($spec, $legs);

        $quoteMap = $this->quoteInChunks($legs);
        $rows = $this->foldStrikes($legs, $quoteMap);

        $quotedLegs = $legs->filter(fn ($l) => isset($quoteMap[$l->id]))->count();
        $status = match (true) {
            $quotedLegs === 0            => 'failed',
            $quotedLegs < $legs->count() => 'partial',
            default                      => 'ok',
        };

        return new CapturedChain(
            underlying: $name,
            segment: $segment,
            expiry: $expiry,
            futureRef: $futureRef,
            futureOi: $futureOi,
            atm: $atm,
            rows: array_values($rows),
            quotedLegs: $quotedLegs,
            status: $status,
        );
    }

    private function nearestExpiry(string $name, string $segment): ?string
    {
        return InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $segment)->where('name', $name)
            ->whereNotNull('option_type')->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->value('expiry_date')?->toDateString();
    }

    /**
     * Front-future LTP + OI (ATM reference + buildup signal) and the strike nearest it.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array{0: ?float, 1: ?int, 2: ?float}  [futureRef, futureOi, atmStrike]
     */
    private function atmReference(array $spec, Collection $legs): array
    {
        [$futSegment, $futType] = $spec['fut'];
        $future = InstrumentMaster::query()
            ->where('source', $this->source())->where('exchange', $futSegment)->where('name', $spec['name'])
            ->where('instrument_type', $futType)->whereNull('option_type')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->first();

        if ($future === null) {
            return [null, null, null];
        }

        $quote = $this->quotes->quotesFor([$future])[$future->id] ?? null;
        $ref = $quote?->ltp;
        if ($ref === null || $ref <= 0) {
            return [null, null, null];
        }

        $atm = $legs->pluck('strike_price')->map(fn ($s) => (float) $s)->unique()
            ->sortBy(fn ($s) => abs($s - $ref))->first();

        return [$ref, (int) $quote->oi, $atm];
    }

    /**
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array<int, \App\Domain\MarketData\DTOs\MarketQuote>
     */
    private function quoteInChunks(Collection $legs): array
    {
        $chunk = (int) config('marketdata.capture.chunk_size', 50);
        $map = [];
        foreach ($legs->chunk($chunk) as $batch) {
            $map += $this->quotes->quotesFor($batch);
        }

        return $map;
    }

    /**
     * Fold CE + PE legs into one row per strike.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @param  array<int, \App\Domain\MarketData\DTOs\MarketQuote>  $quoteMap
     * @return array<string, array<string, mixed>>
     */
    private function foldStrikes(Collection $legs, array $quoteMap): array
    {
        $rows = [];
        foreach ($legs as $leg) {
            $quote = $quoteMap[$leg->id] ?? null;
            if ($quote === null) {
                continue;
            }
            $strike = (string) (float) $leg->strike_price;
            $rows[$strike] ??= ['strike' => (float) $leg->strike_price,
                'ce_oi' => 0, 'ce_ltp' => null, 'ce_volume' => 0,
                'pe_oi' => 0, 'pe_ltp' => null, 'pe_volume' => 0];

            $side = $leg->option_type === 'CE' ? 'ce' : 'pe';
            $rows[$strike]["{$side}_oi"] = (int) $quote->oi;
            $rows[$strike]["{$side}_ltp"] = $quote->ltp;
            $rows[$strike]["{$side}_volume"] = (int) $quote->volume;
        }

        return $rows;
    }
}
