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
    public function __construct(private readonly NseOptionSymbolParser $parser) {}

    public function resolve(StrategyExecution $execution): ?InstrumentMaster
    {
        $symbol = (string) $execution->symbol;
        $reference = $execution->opened_at
            ? CarbonImmutable::parse($execution->opened_at)
            : CarbonImmutable::now();

        $parsed = $this->parser->parse($symbol, $reference);
        if ($parsed !== null) {
            return $this->resolveOption($parsed);
        }

        return $this->resolveBySymbol($symbol, $execution->market);
    }

    private function resolveOption(ParsedSymbol $parsed): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('is_active', true)
            ->where('exchange', $this->derivativeSegment($parsed->exchange))
            ->where('name', $parsed->underlying)
            ->where('option_type', $parsed->optType === 'CALL' ? 'CE' : 'PE')
            ->where('strike_price', $parsed->strike)
            ->whereDate('expiry_date', $parsed->expiry->toDateString())
            ->first();
    }

    private function resolveBySymbol(string $symbol, ?Market $market): ?InstrumentMaster
    {
        $query = InstrumentMaster::query()->where('is_active', true)->where('symbol', $symbol);

        if ($market !== null) {
            $query->where('exchange', strtoupper($market->value));
        }

        return $query->first();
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
