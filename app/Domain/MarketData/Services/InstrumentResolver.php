<?php

namespace App\Domain\MarketData\Services;

use App\Domain\BrokerImport\DTOs\ParsedSymbol;
use App\Domain\BrokerImport\Symbols\NseOptionSymbolParser;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;

/**
 * Resolves an execution to its instrument-master row — the bridge a candle/quote
 * provider crosses to turn a human symbol ("NIFTY 23500 CALL 29 MAY NSE") into a
 * broker token. Option symbols resolve by their coordinates (underlying + expiry +
 * strike + type) in the F&O segment; everything else by exact trading symbol.
 */
final class InstrumentResolver
{
    /**
     * Angel One's instrument type for a spot index ("Nifty 50", "Nifty Bank"). These
     * are the rows that return historical candles; the bare-symbol index rows (e.g.
     * symbol='NIFTY') are non-charting placeholders that return none.
     */
    private const INDEX_TYPE = 'AMXIDX';

    /** Angel One's instrument type for a commodity future ("NATURALGAS25JUN26FUT"). */
    private const FUTURE_TYPE = 'FUTCOM';

    public function __construct(private readonly NseOptionSymbolParser $parser) {}

    public function resolve(StrategyExecution $execution): ?InstrumentMaster
    {
        $reference = $execution->opened_at
            ? CarbonImmutable::parse($execution->opened_at)
            : CarbonImmutable::now();

        return $this->resolveInstrument((string) $execution->symbol, $execution->market, $reference);
    }

    /**
     * Resolve from a bare symbol + market (the MarketInstrument seam). $source pins
     * to one instrument-master origin ('smartapi' | 'kotak') — required now that both
     * coexist, so e.g. a SmartAPI candle call never picks up a Kotak token. A null
     * source preserves the original, source-agnostic behavior.
     */
    public function resolveInstrument(
        string $symbol,
        ?Market $market,
        CarbonImmutable $reference,
        ?string $source = null,
    ): ?InstrumentMaster {
        $parsed = $this->parser->parse($symbol, $reference);
        if ($parsed !== null) {
            return $this->resolveOption($parsed, $source);
        }

        return $this->resolveBySymbol($symbol, $market, $reference, $source);
    }

    private function resolveOption(ParsedSymbol $parsed, ?string $source = null): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('is_active', true)
            ->when($source !== null, fn ($q) => $q->where('source', $source))
            ->where('exchange', $this->derivativeSegment($parsed->exchange))
            ->where('name', $parsed->underlying)
            ->where('option_type', $parsed->optType === 'CALL' ? 'CE' : 'PE')
            ->where('strike_price', $parsed->strike)
            ->whereDate('expiry_date', $parsed->expiry->toDateString())
            ->first();
    }

    private function resolveBySymbol(string $symbol, ?Market $market, CarbonImmutable $reference, ?string $source = null): ?InstrumentMaster
    {
        // A bare underlying (NIFTY, NATURALGAS, …) charts under a specific instrument,
        // not the exact-symbol row (which is a non-charting placeholder or absent):
        //   - an index → its AMXIDX spot instrument (keyed by `name`)
        //   - a commodity → its nearest non-expired FUTCOM future (keyed by `name`)
        // Equities have neither, so they fall through to the exact-symbol match.
        $index = $this->resolveIndex($symbol, $market, $source);
        if ($index !== null) {
            return $index;
        }

        $future = $this->resolveActiveFuture($symbol, $market, $reference, $source);
        if ($future !== null) {
            return $future;
        }

        $query = InstrumentMaster::query()
            ->where('is_active', true)
            ->where('symbol', $symbol)
            ->when($source !== null, fn ($q) => $q->where('source', $source));

        if ($market !== null) {
            $query->where('exchange', strtoupper($market->value));
        }

        return $query->first();
    }

    /** The spot-index instrument for an index underlying, or null for non-index symbols. */
    private function resolveIndex(string $symbol, ?Market $market, ?string $source = null): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('is_active', true)
            ->where('instrument_type', self::INDEX_TYPE)
            ->where('name', $symbol)
            ->when($source !== null, fn ($q) => $q->where('source', $source))
            ->when($market !== null, fn ($q) => $q->where('exchange', strtoupper($market->value)))
            ->first();
    }

    /** The nearest non-expired commodity future for an underlying, or null for non-commodities. */
    private function resolveActiveFuture(string $symbol, ?Market $market, CarbonImmutable $reference, ?string $source = null): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('is_active', true)
            ->where('instrument_type', self::FUTURE_TYPE)
            ->where('name', $symbol)
            ->whereDate('expiry_date', '>=', $reference->toDateString())
            ->when($source !== null, fn ($q) => $q->where('source', $source))
            ->when($market !== null, fn ($q) => $q->where('exchange', strtoupper($market->value)))
            ->orderBy('expiry_date') // front month — nearest non-expired
            ->first();
    }

    /** Options trade in the F&O segment, not the cash one. */
    private function derivativeSegment(string $exchange): string
    {
        return match (strtoupper($exchange)) {
            'NSE'   => 'NFO',
            'BSE'   => 'BFO',
            default => 'MCX', // MCX options/futures share the MCX segment
        };
    }
}
