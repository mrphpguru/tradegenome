<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\BullBearScore;
use App\Domain\MarketData\DTOs\FlowAggregation;
use App\Domain\MarketData\DTOs\MarketStructure;
use App\Domain\MarketData\DTOs\MigrationAlert;
use App\Domain\MarketData\DTOs\MigrationStrike;
use App\Domain\MarketData\DTOs\MigrationTimelinePoint;
use App\Domain\MarketData\DTOs\OiMigrationView;
use App\Domain\MarketData\DTOs\WallMigration;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * OI-migration engine (MD-3 Phase 1). Compares the latest capture against the day's
 * immutable baseline to produce: per-strike writer migration, ATM shift, call/put
 * wall migration, session writer flow, a transparent weighted bull/bear score,
 * market-structure classification, adaptive alerts, and the intraday timeline.
 * Derive-on-read; nothing stored. UI/commentary consume the returned view.
 */
final class OptionChainMigration
{
    /** Bull/bear factor weights — must sum to 100 (per the approved model). */
    private const WEIGHTS = ['atm' => 25, 'flow' => 25, 'pcr' => 20, 'support' => 15, 'resistance' => 15];

    public function today(string $instrument): ?OiMigrationView
    {
        $current = OptionChainCapture::with('strikes')
            ->where('underlying', $instrument)->where('source', 'kotak')
            ->latest('captured_at')->first();
        if ($current === null) {
            return null;
        }

        $tradeDate = $current->captured_at->timezone('Asia/Kolkata')->toDateString();
        $baseline = OptionChainDailyBaseline::with('capture.strikes')
            ->where('instrument', $instrument)->whereDate('trade_date', $tradeDate)->first();
        if ($baseline === null || $baseline->capture === null) {
            return null; // baseline not frozen yet (pre-open)
        }

        $openByStrike = $baseline->capture->strikes->keyBy(fn ($s) => (string) (float) $s->strike);
        $curAtm = $current->atm_strike !== null ? (float) $current->atm_strike : null;
        $openAtm = $baseline->opening_atm !== null ? (float) $baseline->opening_atm : null;

        $strikes = $current->strikes->sortBy(fn ($s) => (float) $s->strike)->values()
            ->map(function ($s) use ($openByStrike, $curAtm, $openAtm) {
                $strike = (float) $s->strike;
                $prior = $openByStrike->get((string) $strike);
                // A strike absent from the (full-chain) baseline = genuinely new OI → measure vs 0.
                $openCe = (int) ($prior->ce_oi ?? 0);
                $openPe = (int) ($prior->pe_oi ?? 0);
                $ceDelta = (int) $s->ce_oi - $openCe;
                $peDelta = (int) $s->pe_oi - $openPe;

                return new MigrationStrike(
                    strike: $strike,
                    openCe: $openCe, curCe: (int) $s->ce_oi, ceDelta: $ceDelta, ceSignal: $this->ceSignal($ceDelta),
                    openPe: $openPe, curPe: (int) $s->pe_oi, peDelta: $peDelta, peSignal: $this->peSignal($peDelta),
                    isCurAtm: $strike === $curAtm, isOpenAtm: $strike === $openAtm,
                );
            });

        $step = $this->strikeStep($strikes);
        $atmShift = ($curAtm !== null && $openAtm !== null) ? $curAtm - $openAtm : null;

        $callWall = $this->wall($strikes, 'CE');
        $putWall = $this->wall($strikes, 'PE');
        $flow = $this->flow($strikes);

        $pcrOpen = $baseline->opening_pcr !== null ? (float) $baseline->opening_pcr : null;
        $pcrCur = ChainMath::pcr($strikes->sum('curPe'), $strikes->sum('curCe'));
        $pcrChange = ($pcrOpen !== null && $pcrCur !== null) ? round($pcrCur - $pcrOpen, 2) : null;

        $score = $this->score($atmShift, $flow, $pcrChange, $putWall, $callWall, $step);
        $structure = new MarketStructure(
            classification: $this->classify($atmShift, $callWall->shift, $putWall->shift, $step, $score->net),
            openAtm: $openAtm, curAtm: $curAtm, atmShift: $atmShift,
            callWall: $callWall, putWall: $putWall,
            pcrOpen: $pcrOpen, pcrCur: $pcrCur, pcrChange: $pcrChange,
        );

        return new OiMigrationView(
            instrument: $instrument,
            expiry: $current->expiry_date->toDateString(),
            currentCaptureId: $current->id,
            strikeStep: $step,
            baselineAt: CarbonImmutable::parse($baseline->captured_at)->timezone('Asia/Kolkata'),
            currentAt: CarbonImmutable::parse($current->captured_at)->timezone('Asia/Kolkata'),
            futureRef: $current->future_ref !== null ? (float) $current->future_ref : null,
            strikes: $strikes,
            structure: $structure,
            flow: $flow,
            score: $score,
            supportByOi: $strikes->sortByDesc('curPe')->take(3)->values(),
            supportByAddition: $strikes->where('peDelta', '>', 0)->sortByDesc('peDelta')->take(3)->values(),
            resistanceByOi: $strikes->sortByDesc('curCe')->take(3)->values(),
            resistanceByAddition: $strikes->where('ceDelta', '>', 0)->sortByDesc('ceDelta')->take(3)->values(),
            alerts: $this->alerts($strikes, $callWall, $putWall, $atmShift, $step),
            timeline: $this->timeline($instrument, $tradeDate),
        );
    }

    private function ceSignal(int $d): string
    {
        return $d > 0 ? 'Call Writing' : ($d < 0 ? 'Call Covering' : '—');
    }

    private function peSignal(int $d): string
    {
        return $d > 0 ? 'Put Writing' : ($d < 0 ? 'Put Unwinding' : '—');
    }

    /** Median gap between consecutive strikes (the instrument's strike step). */
    private function strikeStep(Collection $strikes): float
    {
        $vals = $strikes->pluck('strike')->sort()->values();
        $gaps = [];
        for ($i = 1; $i < $vals->count(); $i++) {
            $g = $vals[$i] - $vals[$i - 1];
            if ($g > 0) {
                $gaps[] = $g;
            }
        }
        if ($gaps === []) {
            return 1.0;
        }
        sort($gaps);

        return (float) $gaps[intdiv(count($gaps), 2)];
    }

    /** @param Collection<int, MigrationStrike> $strikes */
    private function wall(Collection $strikes, string $side): WallMigration
    {
        [$cur, $open] = $side === 'CE' ? ['curCe', 'openCe'] : ['curPe', 'openPe'];
        $curWall = $strikes->sortByDesc($cur)->first();
        $openWall = $strikes->sortByDesc($open)->first();

        return new WallMigration(
            side: $side,
            openStrike: $openWall?->strike,
            curStrike: $curWall?->strike,
            shift: ($curWall && $openWall) ? $curWall->strike - $openWall->strike : null,
            openOi: (int) ($openWall?->{$open} ?? 0),
            curOi: (int) ($curWall?->{$cur} ?? 0),
        );
    }

    /** @param Collection<int, MigrationStrike> $strikes */
    private function flow(Collection $strikes): FlowAggregation
    {
        $ceWritten = $strikes->where('ceDelta', '>', 0)->sum('ceDelta');
        $ceCovered = abs($strikes->where('ceDelta', '<', 0)->sum('ceDelta'));
        $peWritten = $strikes->where('peDelta', '>', 0)->sum('peDelta');
        $peUnwound = abs($strikes->where('peDelta', '<', 0)->sum('peDelta'));
        $netCe = (int) $strikes->sum('ceDelta');
        $netPe = (int) $strikes->sum('peDelta');

        $bias = match (true) {
            $netPe - $netCe > 0 => 'Put-writing dominant (support building)',
            $netPe - $netCe < 0 => 'Call-writing dominant (resistance building)',
            default             => 'Balanced',
        };

        return new FlowAggregation((int) $ceWritten, (int) $ceCovered, (int) $peWritten, (int) $peUnwound, $netCe, $netPe, $bias);
    }

    /** Transparent weighted score — each factor's bullishness in [-1,1] × its weight. */
    private function score(?float $atmShift, FlowAggregation $flow, ?float $pcrChange, WallMigration $put, WallMigration $call, float $step): BullBearScore
    {
        $clamp = fn (float $v) => max(-1.0, min(1.0, $v));
        $denom = max(1, $step * 2);

        $factors = [
            'atm' => [$clamp(($atmShift ?? 0) / $denom), 'ATM '.$this->dir($atmShift).' from open'],
            'flow' => [$clamp(($flow->netPe - $flow->netCe) / (abs($flow->netPe) + abs($flow->netCe) + 1)), $flow->bias],
            'pcr' => [$clamp(($pcrChange ?? 0) / 0.3), 'PCR '.($pcrChange === null ? 'n/a' : ($pcrChange >= 0 ? 'rising' : 'falling'))],
            'support' => [$clamp(($put->shift ?? 0) / $denom), 'Support wall '.$this->dir($put->shift)],
            'resistance' => [$clamp(($call->shift ?? 0) / $denom), 'Resistance wall '.$this->dir($call->shift)],
        ];

        $bull = 0.0;
        $bear = 0.0;
        $drivers = [];
        foreach ($factors as $key => [$value, $note]) {
            $weight = self::WEIGHTS[$key];
            $contribution = round($value * $weight, 1);
            $contribution >= 0 ? $bull += $contribution : $bear += abs($contribution);
            $drivers[] = ['factor' => $key, 'weight' => $weight, 'value' => round($value, 2), 'contribution' => $contribution, 'note' => $note];
        }

        return new BullBearScore((int) round($bull), (int) round($bear), (int) round($bull - $bear), $drivers);
    }

    private function dir(?float $shift): string
    {
        return $shift === null ? 'flat' : ($shift > 0 ? 'up' : ($shift < 0 ? 'down' : 'flat'));
    }

    private function classify(?float $atmShift, ?float $callShift, ?float $putShift, float $step, int $net): string
    {
        $up = fn (?float $x) => $x !== null && $x >= $step;
        $down = fn (?float $x) => $x !== null && $x <= -$step;

        return match (true) {
            $up($putShift) && $up($callShift)     => 'Bullish Expansion',
            $down($putShift) && $down($callShift) => 'Bearish Expansion',
            $up($putShift) && $down($callShift)   => $net >= 0 ? 'Bullish Compression' : 'Bearish Compression',
            $down($putShift) && $up($callShift)   => 'Range Bound',
            $net >= 20                            => 'Bullish Compression',
            $net <= -20                           => 'Bearish Compression',
            ! $up($atmShift) && ! $down($atmShift) => 'Range Bound',
            default                               => 'Neutral',
        };
    }

    /**
     * Adaptive alerts: top-5% OI additions, ≥3× average |ΔOI|, wall migration ≥1 step,
     * ATM shift ≥1 step. Scale-free, so it fires sensibly across every instrument.
     *
     * @param  Collection<int, MigrationStrike>  $strikes
     * @return Collection<int, MigrationAlert>
     */
    private function alerts(Collection $strikes, WallMigration $call, WallMigration $put, ?float $atmShift, float $step): Collection
    {
        $deltas = $strikes->flatMap(fn ($s) => [abs($s->ceDelta), abs($s->peDelta)])->filter()->values();
        $alerts = collect();
        if ($deltas->isEmpty()) {
            return $alerts;
        }

        $sorted = $deltas->sort()->values();
        $p95 = $sorted[(int) min($sorted->count() - 1, floor($sorted->count() * 0.95))];
        $avg3 = $sorted->avg() * 3;
        // Top-5% OR 3× average — either qualifies (adaptive, scale-free).
        $surge = fn (int $d) => $d > 0 && ($d >= $p95 || $d >= $avg3);

        foreach ($strikes as $s) {
            if ($surge($s->ceDelta)) {
                $alerts->push(new MigrationAlert('OI addition', $s->strike, 'CE', $s->ceDelta, 'Call writing surge'));
            }
            if ($surge($s->peDelta)) {
                $alerts->push(new MigrationAlert('OI addition', $s->strike, 'PE', $s->peDelta, 'Put writing surge'));
            }
        }

        if ($call->shift !== null && abs($call->shift) >= $step) {
            $alerts->push(new MigrationAlert('Resistance wall', $call->curStrike, 'CE', $call->curOi, 'Resistance migrated '.$this->dir($call->shift)));
        }
        if ($put->shift !== null && abs($put->shift) >= $step) {
            $alerts->push(new MigrationAlert('Support wall', $put->curStrike, 'PE', $put->curOi, 'Support migrated '.$this->dir($put->shift)));
        }
        if ($atmShift !== null && abs($atmShift) >= $step) {
            $alerts->push(new MigrationAlert('ATM shift', null, null, (int) $atmShift, 'ATM shifted '.$this->dir($atmShift)));
        }

        return $alerts->sortByDesc(fn ($a) => abs($a->delta))->take(10)->values();
    }

    /**
     * Intraday wall/ATM timeline from every capture today.
     *
     * @return Collection<int, MigrationTimelinePoint>
     */
    private function timeline(string $instrument, string $tradeDate): Collection
    {
        return OptionChainCapture::with('strikes')
            ->where('underlying', $instrument)->where('source', 'kotak')
            ->whereDate('captured_at', $tradeDate)->orderBy('captured_at')->get()
            ->map(function (OptionChainCapture $c) {
                $ceWall = $c->strikes->sortByDesc('ce_oi')->first();
                $peWall = $c->strikes->sortByDesc('pe_oi')->first();

                return new MigrationTimelinePoint(
                    time: CarbonImmutable::parse($c->captured_at)->timezone('Asia/Kolkata')->format('H:i'),
                    ceWall: $ceWall ? (float) $ceWall->strike : null,
                    peWall: $peWall ? (float) $peWall->strike : null,
                    atm: $c->atm_strike !== null ? (float) $c->atm_strike : null,
                    pcr: ChainMath::pcr((int) $c->strikes->sum('pe_oi'), (int) $c->strikes->sum('ce_oi')),
                );
            });
    }
}
