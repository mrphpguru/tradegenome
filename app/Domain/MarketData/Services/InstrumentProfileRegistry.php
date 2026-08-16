<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\Trades\Enums\Market;
use Illuminate\Support\Facades\DB;

/**
 * MSE-1A · maps a symbol to its calibration profile. Two asset-class templates
 * (index, commodity future) cover the four target instruments; an unconfigured
 * symbol degrades to the index template rather than failing, so the engine always
 * has thresholds to work with. Thresholds are provisional until tuned against real
 * candles (MSE-1c) — they are data here, not code, so tuning needs no refactor.
 */
final class InstrumentProfileRegistry
{
    /**
     * Seed templates, used when the identity plane has no answer.
     *
     * These are a FALLBACK, not the authority. They were the authority, and that silently decided
     * the answer for anything absent from them — a newly onboarded commodity was profiled as an
     * NSE index, wrong template and wrong market, with nothing to indicate a guess had been made.
     * Identity now decides; these only cover symbols the plane does not know yet.
     */
    private const COMMODITIES = ['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER', 'COPPER'];

    private const BSE_INDICES = ['SENSEX', 'BANKEX'];

    private const KNOWN = ['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'SENSEX', 'NATURALGAS', 'CRUDEOIL'];

    /** @var array<string, array{asset_class: ?string, venue: ?string}|null> per-instance memo */
    private array $memo = [];

    /**
     * Template + venue come from the identity plane (`underlyings.asset_class` + the instrument's
     * exchange) when it knows the symbol, so onboarding a market is enough to profile it correctly
     * with no code edit.
     */
    public function for(string $symbol): InstrumentProfile
    {
        $normalized = $this->normalize($symbol);
        $identity = $this->identity($normalized);

        $isCommodity = $identity !== null
            ? ($identity['asset_class'] === 'commodity')
            : in_array($normalized, self::COMMODITIES, true);

        if ($isCommodity) {
            return $this->commodityFut($normalized, $this->marketFor($identity['venue'] ?? null, Market::MCX));
        }

        $default = in_array($normalized, self::BSE_INDICES, true) ? Market::BSE : Market::NSE;

        return $this->index($normalized, $this->marketFor($identity['venue'] ?? null, $default));
    }

    /** Recognised by the identity plane, or one of the seed templates. */
    public function has(string $symbol): bool
    {
        $normalized = $this->normalize($symbol);

        return $this->identity($normalized) !== null || in_array($normalized, self::KNOWN, true);
    }

    /**
     * The identity plane's view of a symbol, or null when it has none.
     *
     * Returns null rather than throwing when the database is unreachable. This registry is consumed
     * inside deliberately DB-FREE calculation — MarketStateEngine and the state detectors are pure
     * and unit-tested without a database — so acquiring a hard I/O dependency here would push a
     * storage concern into a pure layer. Degrading to the seed templates keeps that layer pure and
     * still answers correctly for every symbol they cover.
     *
     * @return array{asset_class: ?string, venue: ?string}|null
     */
    private function identity(string $symbol): ?array
    {
        if (array_key_exists($symbol, $this->memo)) {
            return $this->memo[$symbol];
        }

        try {
            $row = DB::table('underlyings as u')
                ->leftJoin('instruments as i', function ($j) {
                    $j->on('i.underlying_id', '=', 'u.id')->where('i.is_active', '=', true);
                })
                ->leftJoin('exchange_segments as es', 'es.id', '=', 'i.exchange_segment_id')
                ->leftJoin('exchanges as e', 'e.id', '=', 'es.exchange_id')
                ->whereRaw('UPPER(u.symbol) = ?', [$symbol])
                ->orderBy('i.id')
                ->select(['u.asset_class', 'e.code as venue'])
                ->first();
        } catch (\Throwable) {
            return $this->memo[$symbol] = null;
        }

        return $this->memo[$symbol] = $row === null
            ? null
            : ['asset_class' => $row->asset_class, 'venue' => $row->venue];
    }

    /** Venue code → Market, falling back to the template's usual home when the venue is unknown. */
    private function marketFor(?string $venue, Market $default): Market
    {
        return match (strtoupper((string) $venue)) {
            'NSE' => Market::NSE,
            'BSE' => Market::BSE,
            'MCX' => Market::MCX,
            default => $default,
        };
    }

    private function normalize(string $symbol): string
    {
        return strtoupper(str_replace(' ', '', trim($symbol)));
    }

    /** Low-ATR index template (NIFTY/BANKNIFTY on NSE, SENSEX/BANKEX on BSE). */
    private function index(string $symbol, Market $market = Market::NSE): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: $symbol,
            assetClass: 'index',
            market: $market,
            workingTimeframe: Timeframe::M5,
            atrPeriod: 14,
            atrPctileLookback: 60,
            trendLookback: 20,
            trendMoveAtr: 1.5,
            rangeContainMin: 0.60,
            squeezePctileMax: 0.20,
            minInsideBars: 3,
            warmupBars: 20,
            staleAfterMinutes: 15,
            dwellBars: 2,
            switchMargin: 0.05,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }

    /** High-ATR, news-driven MCX commodity-future template (Natural Gas, Crude). */
    private function commodityFut(string $symbol, Market $market = Market::MCX): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: $symbol,
            assetClass: 'commodity_fut',
            market: $market,
            workingTimeframe: Timeframe::M5,
            atrPeriod: 14,
            atrPctileLookback: 60,
            trendLookback: 20,
            trendMoveAtr: 2.0,        // commodities need a bigger move to call a trend
            rangeContainMin: 0.60,
            squeezePctileMax: 0.20,
            minInsideBars: 3,
            warmupBars: 20,
            staleAfterMinutes: 15,
            dwellBars: 2,
            switchMargin: 0.05,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }
}
