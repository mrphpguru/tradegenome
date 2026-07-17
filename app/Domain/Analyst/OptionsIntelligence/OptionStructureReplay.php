<?php

namespace App\Domain\Analyst\OptionsIntelligence;

use App\Domain\Analyst\OptionsIntelligence\DTOs\AnalystUtterance;
use App\Domain\Analyst\OptionsIntelligence\DTOs\SessionReplayResult;
use App\Domain\Analyst\OptionsIntelligence\DTOs\StructureSnapshot;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Options Intelligence Analyst, replaying one real session minute by minute
 * (docs/option-chain-int-analyst/OIA_PRODUCT_BACKLOG.md — stories OIA-1..4 as a read-only slice).
 *
 * Runs the firm cognition loop over the warehouse: Observe (each captured minute) → Remember
 * (the last spoken structure) → Compare → Judge Importance (the salience bar) → Speak (one
 * evidenced delta) — and stays SILENT on every minute that does not clear the bar. It writes
 * nothing and predicts nothing; it only reports what changed, with the numbers behind it.
 *
 * The bar lives in two tunables so it can be calibrated against real sessions before it is ever
 * wired live: a new OI leader must lead the incumbent by at least $leadMarginPct (a photo-finish
 * is not worth interrupting for), and walls below $minWallOi are ignored as noise.
 */
final class OptionStructureReplay
{
    private const TOP_N = 4;

    public function __construct(
        private readonly float $leadMarginPct = 5.0,
        private readonly int $minWallOi = 0,
        // ATM ticks one strike each way as spot hovers on a boundary; a senior analyst does not
        // narrate that. Only a NET move of at least this many STRIKE STEPS is worth saying. Measured
        // in steps (not % of spot) so it means the same thing across instruments — a % bar fires on
        // every single-strike tick for a tight grid like NIFTY (step 50) but needs two for SENSEX.
        private readonly float $atmMoveSteps = 2.0,
        // A qualifying ATM move must also HOLD its direction for this many consecutive minutes before
        // it is announced, so a round-trip (up then straight back) never gets said. Trades a few
        // minutes of latency for killing the whipsaw.
        private readonly int $atmConfirmBars = 3,
        // Spot wiggles a few points across a wall repeatedly; require it to CLEAR the wall by this
        // fraction of spot before the cross counts, so a boundary jitter fires once, not five times.
        private readonly float $crossBufferPct = 0.1,
    ) {}

    public function forSession(string $underlying, string $date, ?string $expiry = null): SessionReplayResult
    {
        $expiry ??= $this->primaryExpiry($underlying, $date);
        $snapshots = $this->observe($underlying, $date, $expiry);

        $utterances = $this->think($snapshots);

        return new SessionReplayResult(
            underlying: $underlying,
            date: $date,
            minutesObserved: $snapshots->count(),
            firstAt: $snapshots->first()?->at,
            lastAt: $snapshots->last()?->at,
            utterances: $utterances,
            expiry: $expiry,
            current: (new StructureGlanceProjector)->project($snapshots, $utterances, $underlying),
        );
    }

    /**
     * The expiries the warehouse holds for this underlying + date (each a full chain the analyst
     * can replay), oldest first, with how many minutes each was captured. Today that is one entry
     * (nearest expiry); it grows to a tab row per the ref once multi-expiry capture is enabled.
     *
     * @return list<array{expiry: string, mins: int}>
     */
    public function expiriesFor(string $underlying, string $date): array
    {
        return OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->whereDate('captured_at', $date)
            ->whereIn('source', ['kotak', 'smartapi'])
            ->selectRaw('expiry_date, COUNT(DISTINCT captured_at) mins')
            ->groupBy('expiry_date')
            ->orderBy('expiry_date')
            ->get()
            ->map(fn ($r) => ['expiry' => CarbonImmutable::parse($r->expiry_date)->toDateString(), 'mins' => (int) $r->mins])
            ->all();
    }

    /**
     * The expiry the analyst is watching this session — the warehouse captures the nearest expiry
     * (auto-roll), so there is normally one; if a roll straddles the day, the one with the most
     * captured minutes wins. Surfaced so the trader always knows which expiry a read refers to.
     */
    private function primaryExpiry(string $underlying, string $date): ?string
    {
        $value = OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->whereDate('captured_at', $date)
            ->whereIn('source', ['kotak', 'smartapi'])
            ->selectRaw('expiry_date, COUNT(DISTINCT captured_at) mins')
            ->groupBy('expiry_date')
            ->orderByDesc('mins')
            ->value('expiry_date');

        return $value ? CarbonImmutable::parse($value)->toDateString() : null;
    }

    /**
     * Observe + Remember: one structure snapshot per captured minute, chronological. One row per
     * minute — the fullest live capture (highest leg_count) wins when a minute has both a Kotak and
     * a SmartAPI row; the EOD bhavcopy row is excluded (it is settlement data, not an intraday tick).
     *
     * @return Collection<int, StructureSnapshot>
     */
    private function observe(string $underlying, string $date, ?string $expiry = null): Collection
    {
        $captures = OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->whereDate('captured_at', $date)
            ->whereIn('source', ['kotak', 'smartapi'])
            ->when($expiry, fn ($q) => $q->whereDate('expiry_date', $expiry))
            ->orderBy('captured_at')
            ->orderByDesc('leg_count')
            ->get(['id', 'captured_at', 'future_ref', 'atm_strike']);

        $ordered = $captures
            ->groupBy(fn (OptionChainCapture $c) => $c->captured_at->format('Y-m-d H:i'))
            ->map(fn (Collection $rows) => $rows->first())
            ->values();

        // Build snapshots in capture-id chunks so only a slice of the day's strikes is in memory at
        // once — a full day of a heavy chain (BANKNIFTY ~714 strikes × ~360 min, MCX × ~860 min)
        // exhausts the web request's memory limit if hydrated all at once. Read strikes as plain
        // rows (not Eloquent models) — model hydration was the actual memory hog.
        $snapshots = collect();
        foreach ($ordered->chunk(60) as $chunk) {
            $strikesByCapture = DB::table('option_chain_strikes')
                ->whereIn('capture_id', $chunk->pluck('id'))
                ->select('capture_id', 'strike', 'ce_oi', 'pe_oi')
                ->get()
                ->groupBy('capture_id');

            foreach ($chunk as $c) {
                $snapshots->push($this->snapshot($c, $strikesByCapture->get($c->id) ?? collect()));
            }
        }

        return $snapshots;
    }

    /** @param  Collection<int, object{strike: mixed, ce_oi: mixed, pe_oi: mixed}>  $strikes */
    private function snapshot(OptionChainCapture $capture, Collection $strikes): StructureSnapshot
    {
        $putWalls = $this->rankWalls($strikes, 'pe_oi');
        $callWalls = $this->rankWalls($strikes, 'ce_oi');

        return new StructureSnapshot(
            at: CarbonImmutable::parse($capture->captured_at),
            spot: $capture->future_ref !== null ? (float) $capture->future_ref : null,
            atm: $capture->atm_strike !== null ? (float) $capture->atm_strike : null,
            putWalls: $putWalls,
            callWalls: $callWalls,
            strikeStep: $this->strikeStep($strikes),
        );
    }

    /**
     * @param  Collection<int, object>  $strikes
     * @return list<array{strike: float, oi: int}>
     */
    private function rankWalls(Collection $strikes, string $oiColumn): array
    {
        return $strikes
            ->map(fn ($s) => ['strike' => (float) $s->strike, 'oi' => (int) $s->{$oiColumn}])
            ->filter(fn (array $w) => $w['oi'] >= $this->minWallOi && $w['oi'] > 0)
            ->sortByDesc('oi')
            ->take(self::TOP_N)
            ->values()
            ->all();
    }

    /**
     * The strike grid's step = the smallest gap between adjacent strikes in this chain. Lets the
     * ATM bar reason in strikes rather than an instrument-dependent percentage.
     *
     * @param  Collection<int, object>  $strikes
     */
    private function strikeStep(Collection $strikes): ?float
    {
        $values = $strikes->map(fn ($s) => (float) $s->strike)->unique()->sort()->values();
        $step = null;
        for ($i = 1; $i < $values->count(); $i++) {
            $gap = $values[$i] - $values[$i - 1];
            if ($gap > 0 && ($step === null || $gap < $step)) {
                $step = $gap;
            }
        }

        return $step;
    }

    /**
     * Compare → Judge → Speak. Walks the snapshots holding only what it last SAID (not merely what
     * it last saw), so a standing condition is never re-announced and a flicker below the margin
     * stays silent.
     *
     * @param  Collection<int, StructureSnapshot>  $snapshots
     * @return list<AnalystUtterance>
     */
    private function think(Collection $snapshots): array
    {
        $said = [
            'put_leader' => null,   // last announced dominant put strike
            'call_leader' => null,  // last announced dominant call strike
            'atm' => null,          // last announced ATM
            'atm_dir' => null,      // direction (+1/-1) of the ATM move currently being confirmed
            'atm_hold' => 0,        // consecutive minutes that move has held
            'atm_pending' => null,  // the ATM level awaiting confirmation
            'spot_vs_put' => null,  // 'above' | 'below' the announced put leader
            'spot_vs_call' => null, // 'above' | 'below' the announced call leader
        ];
        $utterances = [];

        foreach ($snapshots as $snap) {
            foreach ($this->detect($snap, $said) as $u) {
                $utterances[] = $u;
            }
        }

        return $utterances;
    }

    /**
     * @param  array<string, mixed>  $said  mutated in place as the analyst commits to what it says
     * @return list<AnalystUtterance>
     */
    private function detect(StructureSnapshot $snap, array &$said): array
    {
        $out = [];
        $put = $snap->putLeader();
        $call = $snap->callLeader();

        // --- Dominant put wall changed (leads the incumbent by more than the margin) ---
        if ($put && $put['strike'] !== $said['put_leader']) {
            $prevOi = $this->oiAt($snap->putWalls, $said['put_leader']);
            if ($this->leadsByMargin($put['oi'], $prevOi)) {
                $out[] = new AnalystUtterance($snap->at, 'put_wall_change',
                    $said['put_leader'] === null
                        ? sprintf('Highest put OI is at %s (PE OI %s).', $this->strike($put['strike']), $this->oi($put['oi']))
                        : sprintf('Highest put OI moved to %s, overtaking %s (PE OI %s vs %s).',
                            $this->strike($put['strike']), $this->strike($said['put_leader']), $this->oi($put['oi']), $this->oi($prevOi)),
                    array_values(array_filter([
                        'New leader '.$this->strike($put['strike']).' PE OI '.$this->oi($put['oi']),
                        $said['put_leader'] !== null ? 'Prior leader '.$this->strike($said['put_leader']).' PE OI '.$this->oi($prevOi) : null,
                    ])));
                $said['put_leader'] = $put['strike'];
                $said['spot_vs_put'] = $this->side($snap->spot, $put['strike']);
            }
        }

        // --- Dominant call wall changed ---
        if ($call && $call['strike'] !== $said['call_leader']) {
            $prevOi = $this->oiAt($snap->callWalls, $said['call_leader']);
            if ($this->leadsByMargin($call['oi'], $prevOi)) {
                $out[] = new AnalystUtterance($snap->at, 'call_wall_change',
                    $said['call_leader'] === null
                        ? sprintf('Highest call OI is at %s (CE OI %s).', $this->strike($call['strike']), $this->oi($call['oi']))
                        : sprintf('Highest call OI moved to %s, overtaking %s (CE OI %s vs %s).',
                            $this->strike($call['strike']), $this->strike($said['call_leader']), $this->oi($call['oi']), $this->oi($prevOi)),
                    array_values(array_filter([
                        'New leader '.$this->strike($call['strike']).' CE OI '.$this->oi($call['oi']),
                        $said['call_leader'] !== null ? 'Prior leader '.$this->strike($said['call_leader']).' CE OI '.$this->oi($prevOi) : null,
                    ])));
                $said['call_leader'] = $call['strike'];
                $said['spot_vs_call'] = $this->side($snap->spot, $call['strike']);
            }
        }

        // --- ATM made a net move that HELD (not a one-strike hover, not a round-trip) ---
        if ($snap->atm !== null) {
            $step = $snap->strikeStep ?? ($snap->spot !== null ? $snap->spot * 0.0015 : null);
            $threshold = $step !== null ? $this->atmMoveSteps * $step : INF;
            if ($said['atm'] === null) {
                $said['atm'] = $snap->atm;   // establish silently
            } elseif (abs($snap->atm - $said['atm']) >= $threshold) {
                $dir = $snap->atm > $said['atm'] ? 1 : -1;
                $said['atm_hold'] = $said['atm_dir'] === $dir ? $said['atm_hold'] + 1 : 1;
                $said['atm_dir'] = $dir;
                $said['atm_pending'] = $snap->atm;
                if ($said['atm_hold'] >= $this->atmConfirmBars) {
                    $out[] = new AnalystUtterance($snap->at, 'atm_shift',
                        sprintf('ATM shifted to %s%s.', $this->strike($said['atm_pending']), $snap->spot !== null ? ' (spot '.$this->strike($snap->spot).')' : ''),
                        array_values(array_filter([
                            'ATM '.$this->strike($said['atm']).' → '.$this->strike($said['atm_pending']),
                            $snap->spot !== null ? 'Spot '.$this->strike($snap->spot) : null,
                        ])));
                    $said['atm'] = $said['atm_pending'];   // measure the next move from what was last SAID
                    $said['atm_dir'] = null;
                    $said['atm_hold'] = 0;
                    $said['atm_pending'] = null;
                }
            } else {
                // Back within the bar of the announced ATM before it confirmed — drop the pending move.
                $said['atm_dir'] = null;
                $said['atm_hold'] = 0;
                $said['atm_pending'] = null;
            }
        }

        // When the dominant put and call OI sit on the SAME strike (a pin, common on commodities),
        // it is one level, not two — so a cross is announced once as "the X wall", not duplicated
        // per side. On NSE the walls straddle spot, so this coincidence is rare.
        $coincident = $said['put_leader'] !== null && $said['put_leader'] === $said['call_leader'];

        // --- Spot cleared the dominant put wall (buffered, so a boundary wiggle fires once) ---
        if ($snap->spot !== null && $said['put_leader'] !== null) {
            if ($side = $this->clearedSide($snap->spot, $said['put_leader'])) {
                if ($said['spot_vs_put'] !== null && $side !== $said['spot_vs_put']) {
                    $out[] = new AnalystUtterance($snap->at, 'spot_cross_put',
                        sprintf('Spot crossed %s the %s %s (spot %s).', $side, $this->strike($said['put_leader']), $coincident ? 'wall' : 'put wall', $this->strike($snap->spot)),
                        ['Spot '.$this->strike($snap->spot), ($coincident ? 'Wall ' : 'Put wall ').$this->strike($said['put_leader'])]);
                }
                $said['spot_vs_put'] = $side;
            }
        }

        // --- Spot cleared the dominant call wall (suppressed when it is the same level as the put) ---
        if ($snap->spot !== null && $said['call_leader'] !== null) {
            if ($side = $this->clearedSide($snap->spot, $said['call_leader'])) {
                if (! $coincident && $said['spot_vs_call'] !== null && $side !== $said['spot_vs_call']) {
                    $out[] = new AnalystUtterance($snap->at, 'spot_cross_call',
                        sprintf('Spot crossed %s the %s call wall (spot %s).', $side, $this->strike($said['call_leader']), $this->strike($snap->spot)),
                        ['Spot '.$this->strike($snap->spot), 'Call wall '.$this->strike($said['call_leader'])]);
                }
                $said['spot_vs_call'] = $side;
            }
        }

        return $out;
    }

    /** A new leader is worth mentioning only if it leads the incumbent by more than the margin. */
    private function leadsByMargin(int $newOi, ?int $prevOi): bool
    {
        if ($prevOi === null || $prevOi <= 0) {
            return true;   // first observation, or the incumbent has no OI at this snapshot
        }

        return $newOi >= $prevOi * (1 + $this->leadMarginPct / 100);
    }

    /** @param  list<array{strike: float, oi: int}>  $walls */
    private function oiAt(array $walls, ?float $strike): ?int
    {
        if ($strike === null) {
            return null;
        }
        foreach ($walls as $w) {
            if ($w['strike'] === $strike) {
                return $w['oi'];
            }
        }

        return null;
    }

    private function side(?float $spot, float $strike): ?string
    {
        if ($spot === null) {
            return null;
        }

        return $spot < $strike ? 'below' : 'above';
    }

    /**
     * Which side of a wall spot has definitively CLEARED, or null while it sits within the buffer
     * band around the wall. The band gives the cross hysteresis so a few-point jitter across the
     * strike does not re-announce every minute.
     */
    private function clearedSide(float $spot, float $strike): ?string
    {
        $buffer = $this->crossBufferPct / 100 * $spot;
        if ($spot > $strike + $buffer) {
            return 'above';
        }
        if ($spot < $strike - $buffer) {
            return 'below';
        }

        return null;
    }

    private function strike(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }

    private function oi(?int $value): string
    {
        if ($value === null) {
            return '—';
        }
        if ($value >= 100000) {
            return number_format($value / 100000, 2).'L';
        }
        if ($value >= 1000) {
            return number_format($value / 1000, 1).'K';
        }

        return (string) $value;
    }
}
