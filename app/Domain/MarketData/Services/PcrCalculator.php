<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\PcrBands;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Builds per-strike PCR bands for an option underlying from live OI. Resolves the
 * nearest non-expired expiry, finds the ATM strike nearest a reference price (the
 * front-future LTP), batch-quotes the CE+PE legs from ATM−5 to ATM+5, and folds OI
 * into cumulative band ratios. Reads OI only — no writes, nothing stored.
 */
final class PcrCalculator
{
    /** Strikes either side of ATM that define the bands. */
    private const SPAN = 5;

    public function __construct(private readonly MarketQuoteProvider $quotes) {}

    /**
     * @param  string  $underlying  instrument_master.name, e.g. 'NIFTY'
     * @param  string  $segment     option segment, e.g. 'nse_fo' / 'mcx_fo'
     * @param  float   $reference   spot/future LTP used to locate ATM
     */
    public function bandsFor(string $underlying, string $segment, float $reference): PcrBands
    {
        if ($reference <= 0) {
            return PcrBands::empty();
        }

        $expiry = $this->nearestExpiry($underlying, $segment);
        if ($expiry === null) {
            return PcrBands::empty();
        }

        $options = $this->optionsForExpiry($underlying, $segment, $expiry);
        $strikes = $options->pluck('strike_price')->map(fn ($s) => (float) $s)->unique()->sort()->values();
        if ($strikes->isEmpty()) {
            return PcrBands::empty();
        }

        $atmIndex = $this->atmIndex($strikes, $reference);
        $atm = $strikes[$atmIndex];

        // The full ATM−5 … ATM+5 window (up to 11 strikes; clamped at the chain edges).
        $window = $strikes->slice(max(0, $atmIndex - self::SPAN), 2 * self::SPAN + 1)->values();

        // One batch quote for every CE+PE leg across the window.
        $legs = $options->filter(fn ($o) => $window->contains((float) $o->strike_price));
        $quoteMap = $this->quotes->quotesFor($legs);

        $oi = $this->oiByStrike($legs, $quoteMap); // [strike => ['CE'=>oi,'PE'=>oi]]

        [$bandPe, $bandCe] = $this->totals($oi, $window);

        return new PcrBands(
            atmStrike: $atm,
            expiry: $expiry,
            pcrAtm: $this->ratio($oi, collect([$atm])),
            pcrBand: $bandCe > 0 ? round($bandPe / $bandCe, 2) : null,
            bandPeOi: $bandPe,
            bandCeOi: $bandCe,
            strikeCount: $window->count(),
        );
    }

    private function nearestExpiry(string $underlying, string $segment): ?string
    {
        return InstrumentMaster::query()
            ->where('source', 'kotak')
            ->where('exchange', $segment)
            ->where('name', $underlying)
            ->whereNotNull('option_type')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')
            ->value('expiry_date')
            ?->toDateString();
    }

    /** @return Collection<int, InstrumentMaster> */
    private function optionsForExpiry(string $underlying, string $segment, string $expiry): Collection
    {
        return InstrumentMaster::query()
            ->where('source', 'kotak')
            ->where('exchange', $segment)
            ->where('name', $underlying)
            ->whereIn('option_type', ['CE', 'PE'])
            ->whereDate('expiry_date', $expiry)
            ->whereNotNull('strike_price')
            ->get();
    }

    /** @param Collection<int, float> $strikes */
    private function atmIndex(Collection $strikes, float $reference): int
    {
        $best = 0;
        $bestDiff = INF;
        foreach ($strikes as $i => $strike) {
            $diff = abs($strike - $reference);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $best = $i;
            }
        }

        return $best;
    }

    /**
     * @param  Collection<int, InstrumentMaster>  $legs
     * @param  array<int, \App\Domain\MarketData\DTOs\MarketQuote>  $quoteMap
     * @return array<string, array{CE: float, PE: float}>
     */
    private function oiByStrike(Collection $legs, array $quoteMap): array
    {
        $oi = [];
        foreach ($legs as $leg) {
            $key = (string) (float) $leg->strike_price;
            $oi[$key] ??= ['CE' => 0.0, 'PE' => 0.0];
            $quote = $quoteMap[$leg->id] ?? null;
            if ($quote !== null && in_array($leg->option_type, ['CE', 'PE'], true)) {
                $oi[$key][$leg->option_type] += $quote->oi;
            }
        }

        return $oi;
    }

    /**
     * Cumulative ΣPE_OI ÷ ΣCE_OI across the given strikes; null when call OI is zero.
     *
     * @param  array<string, array{CE: float, PE: float}>  $oi
     * @param  Collection<int, float>  $strikes
     */
    private function ratio(array $oi, Collection $strikes): ?float
    {
        [$pe, $ce] = $this->totals($oi, $strikes);

        return $ce > 0 ? round($pe / $ce, 2) : null;
    }

    /**
     * @param  array<string, array{CE: float, PE: float}>  $oi
     * @param  Collection<int, float>  $strikes
     * @return array{0: float, 1: float}  [Σ PE_OI, Σ CE_OI]
     */
    private function totals(array $oi, Collection $strikes): array
    {
        $ce = 0.0;
        $pe = 0.0;
        foreach ($strikes as $strike) {
            $row = $oi[(string) (float) $strike] ?? null;
            if ($row !== null) {
                $ce += $row['CE'];
                $pe += $row['PE'];
            }
        }

        return [$pe, $ce];
    }
}
