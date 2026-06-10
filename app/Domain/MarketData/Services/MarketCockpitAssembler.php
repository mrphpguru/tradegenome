<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\ExternalQuoteProvider;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\CockpitInstrument;
use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\DTOs\PcrBands;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Read-only integration hub for the Market Cockpit. For each tracked instrument it
 * resolves the front-month future (index/commodity spot isn't quotable on Kotak's
 * REST feed), quotes them in one batch, and layers PCR + breadth on the F&O/index
 * underlyings. Derive-on-read: nothing is stored. FX rows (DXY, USD-INR) come from
 * an external provider and are left pending until that feed is wired.
 */
final class MarketCockpitAssembler
{
    /**
     * Tracked set, in render order. fut = [segment, futures instrument_type];
     * opt = option segment (null → no PCR); breadth = compute advance/decline.
     */
    private const INSTRUMENTS = [
        ['key' => 'NIFTY',      'label' => 'Nifty 50',         'kind' => 'index',     'fut' => ['nse_fo', 'FUTIDX'], 'opt' => 'nse_fo', 'breadth' => true,  'fx' => null,       'usd' => false, 'note' => null],
        ['key' => 'BANKNIFTY',  'label' => 'Bank Nifty',       'kind' => 'index',     'fut' => ['nse_fo', 'FUTIDX'], 'opt' => 'nse_fo', 'breadth' => true,  'fx' => null,       'usd' => false, 'note' => null],
        ['key' => 'NATURALGAS', 'label' => 'Natural Gas',      'kind' => 'commodity', 'fut' => ['mcx_fo', 'FUTCOM'], 'opt' => 'mcx_fo', 'breadth' => false, 'fx' => null,       'usd' => false, 'note' => null],
        ['key' => 'CRUDEOIL',   'label' => 'Crude Oil (WTI)',  'kind' => 'commodity', 'fut' => ['mcx_fo', 'FUTCOM'], 'opt' => 'mcx_fo', 'breadth' => false, 'fx' => null,       'usd' => true,  'note' => 'WTI · MCX ₹ converted to USD via USD-INR'],
        ['key' => 'DXY',        'label' => 'Dollar Index',     'kind' => 'fx',        'fut' => null,                 'opt' => null,     'breadth' => false, 'fx' => 'DXY',      'usd' => false, 'note' => 'Synthesized from ICE component pairs · TwelveData'],
        ['key' => 'USDINR',     'label' => 'USD-INR',          'kind' => 'fx',        'fut' => null,                 'opt' => null,     'breadth' => false, 'fx' => 'USD/INR',  'usd' => false, 'note' => 'via TwelveData'],
    ];

    public function __construct(
        private readonly MarketQuoteProvider $quotes,
        private readonly PcrCalculator $pcr,
        private readonly IndexBreadthService $breadth,
        private readonly ExternalQuoteProvider $external,
    ) {}

    /** @return Collection<int, CockpitInstrument> */
    public function assemble(): Collection
    {
        $futures = $this->resolveFrontFutures();           // key => InstrumentMaster
        $quoteMap = $this->quotes->quotesFor($futures->values());

        $fxSymbols = collect(self::INSTRUMENTS)->pluck('fx')->filter()->values()->all();
        $fxMap = $this->external->quotes($fxSymbols);
        $usdInr = $fxMap['USD/INR']->ltp ?? null;

        return collect(self::INSTRUMENTS)->map(function (array $spec) use ($futures, $quoteMap, $fxMap, $usdInr) {
            $future = $futures->get($spec['key']);
            $quote = $future
                ? ($quoteMap[$future->id] ?? null)
                : ($spec['fx'] !== null ? ($fxMap[$spec['fx']] ?? null) : null);

            // PCR is computed from the INR price BEFORE any USD conversion — the option
            // strikes are in INR, so the ATM reference must be too.
            $pcr = null;
            if ($spec['opt'] !== null && $quote !== null && $quote->ltp > 0) {
                $pcr = $this->pcr->bandsFor($spec['key'], $spec['opt'], $quote->ltp);
            }

            $breadth = $spec['breadth'] ? $this->breadth->breadthFor($spec['key']) : null;

            $note = $spec['note'];
            if ($spec['fx'] !== null && $quote === null) {
                $note = 'External feed unavailable — set TWELVEDATA_API_KEY';
            }

            // MCX commodities quote in ₹; convert price + ATM strike to USD for display
            // (PCR ratios are unitless and unchanged). Falls back to ₹ if USD-INR is down.
            $prefix = '';
            if ($spec['usd'] && $quote !== null && $usdInr > 0) {
                $quote = $this->toUsd($quote, $usdInr);
                $pcr = $pcr ? $this->pcrAtmToUsd($pcr, $usdInr) : null;
                $prefix = '$';
            } elseif ($spec['usd']) {
                $note = 'MCX ₹ — USD-INR unavailable for conversion';
            }

            return new CockpitInstrument(
                key: $spec['key'],
                label: $spec['label'],
                kind: $spec['kind'],
                contractSymbol: $future?->symbol,
                quote: $quote,
                pcr: $pcr,
                breadth: $breadth,
                note: $note,
                pricePrefix: $prefix,
            );
        });
    }

    /** Convert a ₹ quote to USD (per-USD rate). Percent change is currency-agnostic. */
    private function toUsd(MarketQuote $q, float $rate): MarketQuote
    {
        return new MarketQuote(
            instrumentId: $q->instrumentId,
            symbol: $q->symbol,
            exchange: $q->exchange,
            token: $q->token,
            ltp: $q->ltp / $rate,
            change: $q->change / $rate,
            pctChange: $q->pctChange,
            open: $q->open / $rate,
            high: $q->high / $rate,
            low: $q->low / $rate,
            close: $q->close / $rate,
            volume: $q->volume,
            oi: $q->oi,
            updatedAt: $q->updatedAt,
        );
    }

    /** Restate the ATM strike in USD so it reads consistently with the converted price. */
    private function pcrAtmToUsd(PcrBands $p, float $rate): PcrBands
    {
        return new PcrBands(
            atmStrike: $p->atmStrike / $rate,
            expiry: $p->expiry,
            pcrAtm: $p->pcrAtm,
            pcrBand: $p->pcrBand,
            bandPeOi: $p->bandPeOi,
            bandCeOi: $p->bandCeOi,
            strikeCount: $p->strikeCount,
        );
    }

    /**
     * Nearest non-expired future per tracked underlying that has one.
     *
     * @return Collection<string, InstrumentMaster>
     */
    private function resolveFrontFutures(): Collection
    {
        $resolved = collect();

        foreach (self::INSTRUMENTS as $spec) {
            if ($spec['fut'] === null) {
                continue;
            }
            [$segment, $type] = $spec['fut'];

            $future = InstrumentMaster::query()
                ->where('source', 'kotak')
                ->where('exchange', $segment)
                ->where('name', $spec['key'])
                ->where('instrument_type', $type)
                ->whereNull('option_type')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
                ->orderBy('expiry_date')
                ->first();

            if ($future !== null) {
                $resolved->put($spec['key'], $future);
            }
        }

        return $resolved;
    }
}
