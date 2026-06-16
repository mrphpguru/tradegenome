<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\DTOs\CockpitGps;
use App\Domain\MarketData\DTOs\CockpitSetup;
use App\Domain\MarketData\DTOs\InstrumentCockpitView;
use Carbon\CarbonImmutable;

/**
 * MK-1 read-only integration hub for the Instrument Cockpit — mirrors
 * MarketCockpitAssembler / TodayCockpitAssembler. Stitches the Market Match (the
 * moat) with the Market GPS (commentary + levels) and lightweight Active Setups, all
 * derive-on-read over services that already ship. No new tables, no writes.
 */
final class InstrumentCockpitAssembler
{
    /** Trust tiers by occurrence count (mirrors IntelligenceScorecard). */
    private const TIER_HIGH = 100;

    private const TIER_MEDIUM = 50;

    private const MAX_SETUPS = 4;

    public function __construct(
        private readonly MarketMatchService $match,
        private readonly OptionChainMigration $migration,
        private readonly CommentaryEngine $commentary,
        private readonly PatternDetection $patterns,
        private readonly PatternStats $stats,
        private readonly OptionChainAnalytics $analytics,
        private readonly MarketSession $session,
    ) {}

    public function assemble(int $userId, string $symbol): InstrumentCockpitView
    {
        $symbol = $this->resolveSymbol($symbol);

        $match = $this->match->forToday($userId, $symbol);

        $view = $this->migration->today($symbol);
        $gps = $view !== null ? $this->gpsFrom($symbol, $view) : null;
        $setups = $view !== null ? $this->setupsFrom($symbol, $view) : [];

        $open = $this->session->isOpen($this->sessionKey($symbol));

        return new InstrumentCockpitView(
            symbol: $symbol,
            mode: $open ? 'LIVE' : 'CLOSED',
            marketOpen: $open,
            match: $match,
            gps: $gps,
            setups: $setups,
            asOf: CarbonImmutable::now('Asia/Kolkata'),
        );
    }

    private function gpsFrom(string $symbol, \App\Domain\MarketData\DTOs\OiMigrationView $view): CockpitGps
    {
        $commentary = $this->commentary->generate($view);
        $chain = $this->analytics->latestView($symbol);

        $callWall = null;
        $putWall = null;
        if ($chain !== null && $chain->strikes->isNotEmpty()) {
            $callWall = $chain->strikes->sortByDesc('ceOi')->first()?->strike;
            $putWall = $chain->strikes->sortByDesc('peOi')->first()?->strike;
        }

        return new CockpitGps(
            headline: $commentary->headline,
            summary: $commentary->summary,
            price: $chain?->futureRef ?? $view->futureRef,
            callWall: $callWall,
            putWall: $putWall,
            maxPain: $chain?->maxPain,
            pcr: $chain?->pcrFull,
            asOf: $view->currentAt,
        );
    }

    /** @return array<int, CockpitSetup> */
    private function setupsFrom(string $symbol, \App\Domain\MarketData\DTOs\OiMigrationView $view): array
    {
        $detected = $this->patterns->detect($view);
        if ($detected === []) {
            return [];
        }

        $byName = $this->stats->summary($symbol)->keyBy('name');

        return collect($detected)
            ->take(self::MAX_SETUPS)
            ->map(function ($def) use ($byName) {
                $occ = (int) ($byName->get($def->name)['occurrences'] ?? 0);

                return new CockpitSetup(
                    name: $def->name,
                    direction: $def->direction,
                    tier: $this->tierFor($occ),
                    occurrences: $occ,
                );
            })
            ->values()
            ->all();
    }

    private function tierFor(int $occurrences): string
    {
        return match (true) {
            $occurrences < MarketMatchService::MIN_SAMPLE => 'Validating',
            $occurrences < self::TIER_MEDIUM => 'Low',
            $occurrences < self::TIER_HIGH => 'Medium',
            default => 'High',
        };
    }

    private function resolveSymbol(string $symbol): string
    {
        $symbol = strtoupper(trim($symbol));
        $names = collect(config('marketdata.capture.underlyings', []))->pluck('name');

        return $names->contains($symbol) ? $symbol : (string) ($names->first() ?? 'NIFTY');
    }

    private function sessionKey(string $symbol): string
    {
        $spec = collect(config('marketdata.capture.underlyings', []))->firstWhere('name', $symbol);

        return $spec['session'] ?? 'nse';
    }
}
