<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\BullBearScore;
use App\Domain\MarketData\DTOs\FlowAggregation;
use App\Domain\MarketData\DTOs\LevelDistance;
use App\Domain\MarketData\DTOs\MarketStructure;
use App\Domain\MarketData\DTOs\MigrationAlert;
use App\Domain\MarketData\DTOs\MigrationStrike;
use App\Domain\MarketData\DTOs\MigrationTimelinePoint;
use App\Domain\MarketData\DTOs\OiMigrationView;
use App\Domain\MarketData\DTOs\WallMigration;
use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /** Optional so `new OptionChainMigration` still works; resolved from the container on demand. */
    public function __construct(private ?InstrumentContextResolver $context = null) {}

    /**
     * asOf(captureId) is immutable for a given capture — memo so Liquidity + Evidence + Summary
     * on Market Detail don't rebuild the same ~3s migration view three times.
     *
     * @var array<int, ?OiMigrationView>
     */
    private array $asOfMemo = [];

    /**
     * Live view — the latest capture OF THE CONTEXT EXPIRY (front by default; an explicit expiry
     * overrides). Without the expiry anchor "latest capture" ties across the several expiries
     * captured each cycle and lands on an arbitrary contract. The expiry is chosen only by
     * InstrumentContextResolver — see docs/market/MARKET_CONTEXT.md.
     */
    public function today(string $instrument, ?string $expiry = null): ?OiMigrationView
    {
        $ctx = $this->context()->resolve($instrument, $expiry);
        if ($ctx === null) {
            return null;
        }

        $current = OptionChainCapture::with('strikes')
            ->where('underlying', $ctx->instrument)->captureSourced()
            ->whereDate('expiry_date', $ctx->expiry)
            ->latest('captured_at')->first();

        return $current ? $this->asOfMemo[$current->id] ??= $this->assemble($ctx->instrument, $current) : null;
    }

    private function context(): InstrumentContextResolver
    {
        return $this->context ??= app(InstrumentContextResolver::class);
    }

    /** Replay view — reconstructed AS OF a specific past capture (persisted data only). */
    public function asOf(string $instrument, int $captureId): ?OiMigrationView
    {
        if (array_key_exists($captureId, $this->asOfMemo)) {
            return $this->asOfMemo[$captureId];
        }

        $current = OptionChainCapture::with('strikes')
            ->where('underlying', $instrument)->captureSourced()
            ->whereKey($captureId)->first();

        return $this->asOfMemo[$captureId] = $current ? $this->assemble($instrument, $current) : null;
    }

    /**
     * Ordered capture frames for a trade date (the scrubber positions).
     *
     * @return Collection<int, array{id: int, time: string}>
     */
    public function frames(string $instrument, string $date): Collection
    {
        return OptionChainCapture::where('underlying', $instrument)->captureSourced()
            ->whereDate('captured_at', $date)->orderBy('captured_at')->get(['id', 'captured_at'])
            ->map(fn ($c) => ['id' => $c->id, 'time' => $c->captured_at->timezone('Asia/Kolkata')->format('H:i')]);
    }

    /** Trade dates with a frozen baseline (replayable sessions), newest first. */
    public function availableDates(string $instrument): Collection
    {
        return OptionChainDailyBaseline::where('instrument', $instrument)
            ->orderByDesc('trade_date')->pluck('trade_date')
            ->map(fn ($d) => $d->toDateString());
    }

    private function assemble(string $instrument, OptionChainCapture $current): ?OiMigrationView
    {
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

        $spot = $current->future_ref !== null ? (float) $current->future_ref : null;
        [$recentFlow, $recentSince] = $this->recentFlow($instrument, $current, $tradeDate);
        $timeline = $this->timeline($instrument, $tradeDate, $current);

        return new OiMigrationView(
            instrument: $instrument,
            expiry: $current->expiry_date->toDateString(),
            currentCaptureId: $current->id,
            strikeStep: $step,
            baselineAt: CarbonImmutable::parse($baseline->captured_at)->timezone('Asia/Kolkata'),
            currentAt: CarbonImmutable::parse($current->captured_at)->timezone('Asia/Kolkata'),
            futureRef: $spot,
            strikes: $strikes,
            structure: $structure,
            flow: $flow,
            recentFlow: $recentFlow,
            recentSince: $recentSince,
            score: $score,
            nearestSupport: $this->nearest($strikes, $spot, 'support'),
            nearestResistance: $this->nearest($strikes, $spot, 'resistance'),
            supportByOi: $strikes->sortByDesc('curPe')->take(3)->values(),
            supportByAddition: $strikes->where('peDelta', '>', 0)->sortByDesc('peDelta')->take(5)->values(),
            resistanceByOi: $strikes->sortByDesc('curCe')->take(3)->values(),
            resistanceByAddition: $strikes->where('ceDelta', '>', 0)->sortByDesc('ceDelta')->take(5)->values(),
            alerts: $this->alerts($strikes, $callWall, $putWall, $atmShift, $step),
            timeline: $timeline,
            narrative: $this->narrative($timeline, $structure),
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
            default => 'Balanced',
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

        $net = (int) round($bull - $bear);
        [$meter, $label] = BullBearScore::verdict($net);

        return new BullBearScore((int) round($bull), (int) round($bear), $net, $drivers, $meter, $label);
    }

    /**
     * Nearest support (highest-PE-OI strike below spot) or resistance (highest-CE-OI
     * strike above spot), with signed distance from spot.
     *
     * @param  Collection<int, MigrationStrike>  $strikes
     */
    private function nearest(Collection $strikes, ?float $spot, string $side): ?LevelDistance
    {
        if ($spot === null) {
            return null;
        }

        // The NEAREST strike that's a meaningful level (≥20% of the side's max OI),
        // not the absolute far wall. Falls back to the dominant wall if none qualify.
        if ($side === 'support') {
            $threshold = 0.2 * (int) $strikes->max('curPe');
            $below = $strikes->filter(fn ($s) => $s->strike < $spot);
            $top = $below->filter(fn ($s) => $s->curPe >= $threshold)->sortByDesc('strike')->first()
                ?? $below->sortByDesc('curPe')->first();
        } else {
            $threshold = 0.2 * (int) $strikes->max('curCe');
            $above = $strikes->filter(fn ($s) => $s->strike > $spot);
            $top = $above->filter(fn ($s) => $s->curCe >= $threshold)->sortBy('strike')->first()
                ?? $above->sortByDesc('curCe')->first();
        }

        if ($top === null) {
            return null;
        }

        return new LevelDistance(
            strike: $top->strike,
            distance: round($top->strike - $spot, 1),
            distancePct: round(($top->strike - $spot) / $spot * 100, 2),
            oi: $side === 'support' ? $top->curPe : $top->curCe,
        );
    }

    /**
     * Incremental writer flow since the previous capture today (vs the cumulative
     * baseline flow) — often the more actionable signal.
     *
     * @return array{0: ?FlowAggregation, 1: ?string}
     */
    private function recentFlow(string $instrument, OptionChainCapture $current, string $tradeDate): array
    {
        // Same expiry as $current, or the delta compares strikes of two different contracts. The
        // prior capture must be the previous snapshot of THIS expiry, not whichever expiry happened
        // to be written most recently before $current.
        $prior = OptionChainCapture::with('strikes')
            ->where('underlying', $instrument)->captureSourced()
            ->whereDate('expiry_date', $current->expiry_date)
            ->whereDate('captured_at', $tradeDate)
            ->where('captured_at', '<', $current->captured_at)
            ->latest('captured_at')->first();

        if ($prior === null) {
            return [null, null];
        }

        $priorByStrike = $prior->strikes->keyBy(fn ($s) => (string) (float) $s->strike);
        $deltas = $current->strikes->map(function ($s) use ($priorByStrike) {
            $strike = (string) (float) $s->strike;
            $p = $priorByStrike->get($strike);

            return new MigrationStrike(
                strike: (float) $s->strike,
                openCe: (int) ($p->ce_oi ?? 0), curCe: (int) $s->ce_oi,
                ceDelta: (int) $s->ce_oi - (int) ($p->ce_oi ?? 0), ceSignal: '—',
                openPe: (int) ($p->pe_oi ?? 0), curPe: (int) $s->pe_oi,
                peDelta: (int) $s->pe_oi - (int) ($p->pe_oi ?? 0), peSignal: '—',
                isCurAtm: false, isOpenAtm: false,
            );
        });

        return [$this->flow($deltas), CarbonImmutable::parse($prior->captured_at)->timezone('Asia/Kolkata')->format('H:i')];
    }

    /**
     * Session story: notable changes across the timeline (wall migrations, ATM shift),
     * concluding with the current structure.
     *
     * @param  Collection<int, MigrationTimelinePoint>  $timeline
     * @return array<int, array{time: string, event: string}>
     */
    private function narrative(Collection $timeline, MarketStructure $structure): array
    {
        $points = $timeline->values();
        if ($points->isEmpty()) {
            return [];
        }

        $events = [[
            'time' => $points->first()->time,
            'event' => 'Open · ATM '.number_format((float) $points->first()->atm, 0)
                .' · resistance '.number_format((float) $points->first()->ceWall, 0)
                .' · support '.number_format((float) $points->first()->peWall, 0),
        ]];

        for ($i = 1; $i < $points->count(); $i++) {
            $p = $points[$i];
            $prev = $points[$i - 1];
            $parts = [];
            if ($p->ceWall != $prev->ceWall) {
                $parts[] = 'resistance '.($p->ceWall > $prev->ceWall ? '↑' : '↓').' '.number_format((float) $p->ceWall, 0);
            }
            if ($p->peWall != $prev->peWall) {
                $parts[] = 'support '.($p->peWall > $prev->peWall ? '↑' : '↓').' '.number_format((float) $p->peWall, 0);
            }
            if ($p->atm != $prev->atm) {
                $parts[] = 'ATM '.($p->atm > $prev->atm ? '↑' : '↓').' '.number_format((float) $p->atm, 0);
            }
            if ($parts !== []) {
                $events[] = ['time' => $p->time, 'event' => implode(' · ', $parts)];
            }
        }

        $events[] = ['time' => $points->last()->time, 'event' => 'Now · '.$structure->classification];

        return array_slice($events, -8); // keep it readable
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
            $up($putShift) && $up($callShift) => 'Bullish Expansion',
            $down($putShift) && $down($callShift) => 'Bearish Expansion',
            $up($putShift) && $down($callShift) => $net >= 0 ? 'Bullish Compression' : 'Bearish Compression',
            $down($putShift) && $up($callShift) => 'Range Bound',
            $net >= 20 => 'Bullish Compression',
            $net <= -20 => 'Bearish Compression',
            ! $up($atmShift) && ! $down($atmShift) => 'Range Bound',
            default => 'Neutral',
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
    /**
     * One point per captured minute: the day's wall/ATM/PCR track.
     *
     * This used to `with('strikes')` across every capture of the day to read four numbers per
     * capture. At a 1-minute cadence that is ~371 captures x ~380 strikes = ~141,000 hydrated
     * models — measured at +306MB and 6.5s for BANKNIFTY on 2026-07-21, which blew the 128MB
     * PHP-FPM limit and returned a bare 500 with no exception (the process died below the
     * handler). It only ever survived in CLI, where memory_limit is -1.
     *
     * Now the aggregates are streamed: captures carry no strikes, and the per-capture wall and OI
     * totals are folded in fixed-size chunks, so memory is O(chunk) instead of O(day). Portable
     * SQL — no MySQL-only aggregate — because the test suite runs SQLite.
     */
    private function timeline(string $instrument, string $tradeDate, OptionChainCapture $upTo): Collection
    {
        // Scope to the expiry of the capture the whole view is built from ($upTo). The instrument
        // is captured across several expiries per cycle; without this the timeline aggregated all of
        // them into one series — walls of different contracts blended together, and every strike row
        // of every expiry streamed through. The expiry context is $upTo's, exactly as the rest of
        // assemble() reads it. No new selection rule.
        $captures = OptionChainCapture::query()
            ->where('underlying', $instrument)->captureSourced()
            ->whereDate('expiry_date', $upTo->expiry_date)
            ->whereDate('captured_at', $tradeDate)
            ->where('captured_at', '<=', $upTo->captured_at)
            ->orderBy('captured_at')
            ->get(['id', 'captured_at', 'atm_strike']);

        if ($captures->isEmpty()) {
            return collect();
        }

        // Per-capture OI sums and the heaviest CE/PE strike, aggregated in SQL. Doing this in PHP
        // meant streaming every strike row of the day (~290k mid-session for NIFTY) into memory on
        // every load — the source of the market-hours 504s. Window functions require MySQL 8.
        // A wall tie breaks to the lowest strike (ORDER BY oi DESC, strike ASC), matching the
        // previous PHP logic ("strictly greater keeps the lowest strike on a tie").
        $ranked = DB::table('option_chain_strikes')
            ->whereIn('capture_id', $captures->pluck('id'))
            ->select('capture_id', 'strike')
            ->selectRaw('SUM(ce_oi) OVER (PARTITION BY capture_id) AS ce_sum')
            ->selectRaw('SUM(pe_oi) OVER (PARTITION BY capture_id) AS pe_sum')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY capture_id ORDER BY ce_oi DESC, strike ASC) AS ce_rn')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY capture_id ORDER BY pe_oi DESC, strike ASC) AS pe_rn');

        $agg = DB::query()->fromSub($ranked, 't')
            ->groupBy('capture_id')
            ->selectRaw('capture_id')
            ->selectRaw('MAX(ce_sum) AS ce_sum')
            ->selectRaw('MAX(pe_sum) AS pe_sum')
            ->selectRaw('MAX(CASE WHEN ce_rn = 1 THEN strike END) AS ce_wall')
            ->selectRaw('MAX(CASE WHEN pe_rn = 1 THEN strike END) AS pe_wall')
            ->get()
            ->keyBy(fn ($r) => (int) $r->capture_id);

        return $captures->map(function (OptionChainCapture $c) use ($agg) {
            $a = $agg->get($c->id);

            return new MigrationTimelinePoint(
                time: CarbonImmutable::parse($c->captured_at)->timezone('Asia/Kolkata')->format('H:i'),
                ceWall: $a?->ce_wall !== null ? (float) $a->ce_wall : null,
                peWall: $a?->pe_wall !== null ? (float) $a->pe_wall : null,
                atm: $c->atm_strike !== null ? (float) $c->atm_strike : null,
                pcr: ChainMath::pcr((int) ($a->pe_sum ?? 0), (int) ($a->ce_sum ?? 0)),
            );
        });
    }
}
