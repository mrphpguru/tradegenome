<?php

namespace App\Domain\Analyst\OptionsIntelligence;

use App\Domain\Analyst\OptionsIntelligence\DTOs\OiMigrationRow;
use App\Domain\Analyst\OptionsIntelligence\DTOs\OiMigrationSide;
use App\Domain\Analyst\OptionsIntelligence\DTOs\OiMigrationView;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Capital Migration Heatmap — read-only projection over the same captured option-chain snapshots
 * the analyst already replays (docs/option-chain-int-analyst). For the last hour of a session it
 * answers "where are option writers concentrating their money right now, and how did they get
 * there?": which top-5 strikes gained/lost OI, the rank they climbed or collapsed through, and the
 * dominant loss→gain flow.
 *
 * It writes nothing and adds no capture. Unlike the salience replay (which keeps only the top few
 * walls per minute), this needs the full per-strike OI to compute true ranks and top-5, so it reads
 * option_chain_strikes directly — but only for a handful of sampled checkpoints in the window, so
 * the query stays cheap.
 */
final class OiMigrationProjector
{
    private const WINDOW_MINUTES = 60;   // the last hour — the expiry trader's decision window

    private const COLS = 5;              // fixed columns: the window's span divided into 5 time slices

    private const ROWS = 5;              // top-5 strikes per side

    private const SUDDEN = 0.60;         // ≥ this share of the build in one interval reads as sudden

    private const ACCEL = 0.40;

    /** Format checkpoint clock labels — 'g:i' intraday, 'j M' for the multi-day daily-close mode. */
    private string $timeFmt = 'g:i';

    /** OI display scale, calibrated per board — see calibrateOiScale(). */
    private int $oiDiv = 100000;

    private string $oiUnit = 'L';

    /**
     * @param  int|null  $windowMinutes  last N minutes; null = full day
     * @param  string|null  $customFrom  custom window start. A time 'H:i' or a datetime 'Y-m-d\TH:i';
     *                                   a datetime whose date differs from $customTo switches to
     *                                   multi-day daily-close mode (pinned to $expiry).
     */
    public function project(string $underlying, string $date, ?string $expiry, ?int $windowMinutes = self::WINDOW_MINUTES, ?string $customFrom = null, ?string $customTo = null): OiMigrationView
    {
        $isCustom = $customFrom !== null && $customTo !== null && $customFrom !== '' && $customTo !== '';
        $from = $to = null;
        $multiDay = false;
        if ($isCustom && str_contains($customFrom, 'T') && str_contains($customTo, 'T')) {
            $from = CarbonImmutable::parse($customFrom, 'Asia/Kolkata');
            $to = CarbonImmutable::parse($customTo, 'Asia/Kolkata');
            if ($to->lessThan($from)) {
                [$from, $to] = [$to, $from];
            }
            $multiDay = $from->toDateString() !== $to->toDateString();
        }

        // --- Choose the checkpoints (columns) ---
        if ($multiDay) {
            $this->timeFmt = 'j M';
            $mode = 'daily';
            $checkpoints = $this->dailyCloses($underlying, $expiry, $from->toDateString(), $to->toDateString());
            if (count($checkpoints) < 2) {
                return $this->empty($underlying, $expiry, 'Not enough days captured for this expiry in that range yet.');
            }
            $windowNote = 'daily close · OI compared within the '.($expiry ? CarbonImmutable::parse($expiry)->format('j M') : 'same').' expiry only';
        } else {
            $this->timeFmt = 'g:i';
            $mode = 'intraday';
            $theDate = $from?->toDateString() ?? $date;
            $minutes = $this->minutes($underlying, $theDate, $expiry);
            if ($minutes->count() < 2) {
                return $this->empty($underlying, $expiry, 'Not enough captured minutes in this session to trace a migration yet.');
            }
            [$wm, $ft, $tt] = $from !== null
                ? [null, $from->format('H:i'), $to->format('H:i')]   // custom same-day time window
                : [$windowMinutes, ($isCustom ? $customFrom : null), ($isCustom ? $customTo : null)];
            $checkpoints = $this->sample($minutes, $wm, $ft, $tt);
            if (count($checkpoints) < 2) {
                return $this->empty($underlying, $expiry, 'Not enough captured minutes in the selected window to trace a migration.');
            }
            // A preset longer than the data collapses onto the whole session — say so.
            $spanMin = (int) round($minutes->first()->captured_at->diffInSeconds($minutes->last()->captured_at) / 60);
            $windowNote = ($from === null && $windowMinutes !== null && $spanMin < $windowMinutes)
                ? "only {$spanMin}m captured this session — showing all of it"
                : null;
        }

        $strikesByCapture = DB::table('option_chain_strikes')
            ->whereIn('capture_id', array_column($checkpoints, 'id'))
            ->select('capture_id', 'strike', 'ce_oi', 'pe_oi')
            ->get()
            ->groupBy('capture_id');

        $cols = [];
        $priceTrack = [];
        $lastIdx = count($checkpoints) - 1;
        foreach ($checkpoints as $i => $c) {
            $cols[] = [
                'label' => $this->label($c->captured_at),
                'isNow' => $i === $lastIdx,
            ];
            $priceTrack[] = [
                'future' => $c->future_ref !== null ? $this->strike((float) $c->future_ref) : '—',
                'atm' => $c->atm_strike !== null ? $this->strike((float) $c->atm_strike) : '—',
            ];
        }

        // Distance reference = the future price at the last checkpoint (the OIA's price line; no
        // separate cash spot is captured).
        $lastCp = $checkpoints[$lastIdx];
        $refPrice = $lastCp->future_ref !== null ? (float) $lastCp->future_ref : null;
        $step = $this->strikeStep($strikesByCapture->get($lastCp->id) ?? collect());

        // Calibrate the OI unit once for the whole board, so CE and PE read in the same unit.
        $maxOi = 0;
        foreach ($strikesByCapture as $rows) {
            foreach ($rows as $s) {
                $maxOi = max($maxOi, (int) $s->ce_oi, (int) $s->pe_oi);
            }
        }
        $this->calibrateOiScale($maxOi);

        $call = $this->side($checkpoints, $strikesByCapture, 'ce_oi', 'Calls', 'CE', $refPrice, $step);
        $put = $this->side($checkpoints, $strikesByCapture, 'pe_oi', 'Puts', 'PE', $refPrice, $step);

        $first = $this->label($checkpoints[0]->captured_at);
        $last = $this->label($lastCp->captured_at);

        return new OiMigrationView(
            hasData: $call !== null || $put !== null,
            underlying: $underlying,
            expiry: $expiry,
            windowLabel: "{$first} → {$last}".($mode === 'daily' ? ' · daily close' : ''),
            nowLabel: $last,
            cols: $cols,
            call: $call,
            put: $put,
            future: $refPrice !== null ? $this->strike($refPrice) : '—',
            atm: $lastCp->atm_strike !== null ? $this->strike((float) $lastCp->atm_strike) : '—',
            priceTrack: $priceTrack,
            mode: $mode,
            windowNote: $windowNote,
            emptyReason: ($call === null && $put === null)
                ? 'No open interest on either side in this window.'
                : null,
            oiUnit: $this->oiUnit,
        );
    }

    /** A checkpoint's clock label in the current mode's format (IST). */
    private function label(mixed $at): string
    {
        return $this->ist($at)->format($this->timeFmt);
    }

    /**
     * The daily-close checkpoint for each trading day in [fromDate, toDate], pinned to $expiry: the
     * last captured minute of each day (fullest chain on a tie). Thinned to COLS evenly-spaced days
     * if the range is longer. Oldest → newest.
     *
     * @return list<object{id: int, captured_at: CarbonImmutable, future_ref: mixed, atm_strike: mixed}>
     */
    private function dailyCloses(string $underlying, ?string $expiry, string $fromDate, string $toDate): array
    {
        $closes = OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->captureSourced()
            ->when($expiry, fn ($q) => $q->whereDate('expiry_date', $expiry))
            ->whereDate('captured_at', '>=', $fromDate)
            ->whereDate('captured_at', '<=', $toDate)
            ->orderBy('captured_at')
            ->orderByDesc('leg_count')
            ->get(['id', 'captured_at', 'future_ref', 'atm_strike', 'leg_count'])
            ->groupBy(fn (OptionChainCapture $c) => $c->captured_at->format('Y-m-d'))
            ->map(function (Collection $dayRows) {
                $maxTs = $dayRows->max(fn (OptionChainCapture $c) => $c->captured_at->getTimestamp());
                $close = $dayRows->filter(fn (OptionChainCapture $c) => $c->captured_at->getTimestamp() === $maxTs)
                    ->sortByDesc('leg_count')->first();

                return (object) [
                    'id' => (int) $close->id,
                    'captured_at' => CarbonImmutable::parse($close->captured_at),
                    'future_ref' => $close->future_ref,
                    'atm_strike' => $close->atm_strike,
                ];
            })
            ->values()
            ->sortBy(fn ($c) => $c->captured_at->getTimestamp())
            ->values();

        if ($closes->count() <= self::COLS) {
            return $closes->all();
        }

        $n = $closes->count();
        $picked = [];
        for ($k = 0; $k < self::COLS; $k++) {
            $idx = (int) round($k * ($n - 1) / (self::COLS - 1));
            $picked[$idx] = $closes[$idx];
        }
        ksort($picked);

        return array_values($picked);
    }

    /** Smallest gap between adjacent strikes present at a checkpoint (the grid step). */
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
     * One captured row per minute in the session (fullest chain wins a tie), oldest → newest.
     *
     * @return Collection<int, object{id: int, captured_at: CarbonImmutable}>
     */
    private function minutes(string $underlying, string $date, ?string $expiry): Collection
    {
        return OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->whereDate('captured_at', $date)
            ->captureSourced()
            ->when($expiry, fn ($q) => $q->whereDate('expiry_date', $expiry))
            ->orderBy('captured_at')
            ->orderByDesc('leg_count')
            ->get(['id', 'captured_at', 'future_ref', 'atm_strike'])
            ->groupBy(fn (OptionChainCapture $c) => $c->captured_at->format('Y-m-d H:i'))
            ->map(fn (Collection $rows) => (object) [
                'id' => (int) $rows->first()->id,
                'captured_at' => CarbonImmutable::parse($rows->first()->captured_at),
                'future_ref' => $rows->first()->future_ref,
                'atm_strike' => $rows->first()->atm_strike,
            ])
            ->values();
    }

    /**
     * The checkpoints to draw: the selected window's clock span divided into COLS equal TIME slices,
     * each snapped to its nearest captured minute (deduped, so a sparse window yields fewer). Dividing
     * by time — not by row count — spreads the columns evenly across the real clock and tolerates
     * capture gaps. On a live session the window is anchored to the newest captured minute, so a
     * relative preset (30m / 1h / 2h / full) rolls forward as new minutes land.
     *
     * Window is the last $windowMinutes (null = full day), or a custom IST 'H:i' [$from, $to] range.
     *
     * @param  Collection<int, object{id: int, captured_at: CarbonImmutable}>  $minutes
     * @return list<object{id: int, captured_at: CarbonImmutable}>
     */
    private function sample(Collection $minutes, ?int $windowMinutes, ?string $fromTime = null, ?string $toTime = null): array
    {
        if ($fromTime !== null && $toTime !== null && $fromTime !== '' && $toTime !== '') {
            $window = $minutes->filter(function ($m) use ($fromTime, $toTime) {
                $t = $this->ist($m->captured_at)->format('H:i');

                return $t >= $fromTime && $t <= $toTime;
            })->values();
        } elseif ($windowMinutes === null) {
            $window = $minutes;   // full day = first → last captured minute
        } else {
            $start = $minutes->last()->captured_at->subMinutes($windowMinutes);
            $window = $minutes->filter(fn ($m) => $m->captured_at->greaterThanOrEqualTo($start))->values();
        }

        if ($window->count() < 2) {
            $window = $minutes;   // empty/too-narrow selection — fall back to everything captured
        }
        if ($window->count() <= self::COLS) {
            return $window->all();   // already at or under the target column count
        }

        // Divide the window's span into COLS-1 equal time steps; snap each boundary to nearest capture.
        $startT = $window->first()->captured_at;
        $totalSec = $startT->diffInSeconds($window->last()->captured_at);
        if ($totalSec <= 0) {
            return [$window->first()];
        }

        $picked = [];
        for ($k = 0; $k < self::COLS; $k++) {
            $target = $startT->addSeconds((int) round($k * $totalSec / (self::COLS - 1)));
            $best = null;
            $bestDiff = null;
            foreach ($window as $m) {
                $d = abs($m->captured_at->diffInSeconds($target));
                if ($bestDiff === null || $d < $bestDiff) {
                    $bestDiff = $d;
                    $best = $m;
                }
            }
            $picked[$best->id] = $best;   // key by id → dedup when two slices snap to the same capture
        }

        return collect($picked)->sortBy(fn ($m) => $m->captured_at->getTimestamp())->values()->all();
    }

    /**
     * Build one side's migration: top-5 strikes by peak OI across the window, each with its
     * per-checkpoint OI/rank, plus the summary that leads the widget.
     *
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     * @param  Collection<int|string, Collection<int, object>>  $strikesByCapture
     */
    private function side(array $checkpoints, Collection $strikesByCapture, string $col, string $label, string $code, ?float $refPrice, ?float $step): ?OiMigrationSide
    {
        // Per checkpoint: strike → oi (>0) and strike → true rank (1 = highest OI that minute).
        $oiAt = [];
        $rankAt = [];
        foreach ($checkpoints as $i => $c) {
            $rows = ($strikesByCapture->get($c->id) ?? collect())
                ->map(fn ($s) => ['strike' => (float) $s->strike, 'oi' => (int) $s->{$col}])
                ->filter(fn ($w) => $w['oi'] > 0)
                ->sortByDesc('oi')
                ->values();

            $oiMap = [];
            $rankMap = [];
            foreach ($rows as $r => $w) {
                $key = $this->key($w['strike']);
                $oiMap[$key] = $w['oi'];
                $rankMap[$key] = $r + 1;
            }
            $oiAt[$i] = $oiMap;
            $rankAt[$i] = $rankMap;
        }

        // Candidate strikes = anything that touched the top-5 at any checkpoint; pick the ROWS with
        // the highest peak OI (keeps former leaders and fresh entrants, not just the current board).
        $peak = [];
        foreach ($rankAt as $i => $rankMap) {
            foreach ($rankMap as $key => $rank) {
                if ($rank <= self::ROWS) {
                    $peak[$key] = max($peak[$key] ?? 0, $oiAt[$i][$key]);
                }
            }
        }
        if ($peak === []) {
            return null;
        }
        arsort($peak);
        $selected = array_slice(array_keys($peak), 0, self::ROWS);

        $last = count($checkpoints) - 1;

        // Order rows by current rank (present-now first, ascending), then by peak for any already gone.
        usort($selected, function ($a, $b) use ($rankAt, $last, $peak) {
            $ra = $rankAt[$last][$a] ?? PHP_INT_MAX;
            $rb = $rankAt[$last][$b] ?? PHP_INT_MAX;

            return $ra !== $rb ? $ra <=> $rb : ($peak[$b] <=> $peak[$a]);
        });

        // Assemble per-strike facts first (needed to pick the summary before formatting rows).
        $facts = [];
        foreach ($selected as $key) {
            $strike = (float) $key;
            $oiN = [];
            $ranks = [];
            $firstOi = null;
            $enteredAt = null;
            foreach ($checkpoints as $i => $c) {
                $oi = $oiAt[$i][$key] ?? null;
                $oiN[$i] = $oi !== null ? round($oi / $this->oiDiv, 2) : null;
                $ranks[$i] = $rankAt[$i][$key] ?? null;
                if ($firstOi === null && $oi !== null) {
                    $firstOi = $oi;
                }
                if ($enteredAt === null && ($ranks[$i] !== null && $ranks[$i] <= self::ROWS)) {
                    $enteredAt = $i;
                }
            }
            $nowOi = $oiAt[$last][$key] ?? 0;
            $baseOi = $oiAt[0][$key] ?? 0; // OI at window open (0 if the strike was absent then)
            $facts[$key] = [
                'strike' => $strike,
                'oiN' => $oiN,
                'ranks' => $ranks,
                'nowOi' => $nowOi,
                'doi' => $nowOi - $baseOi,
                'peakOi' => $peak[$key],
                'rankFrom' => $rankAt[0][$key] ?? null,
                'currentRank' => $rankAt[$last][$key] ?? null,
                'enteredAt' => $enteredAt,
                'firstOi' => $firstOi,
            ];
        }

        $summary = $this->summarise($facts, $checkpoints, $last);

        $buildKey = $summary['build']['key'] ?? null;
        $unwindKey = $summary['unwind']['key'] ?? null;
        $destKey = $summary['dest']['key'] ?? null;

        $max = 0.0;
        foreach ($facts as $f) {
            foreach ($f['oiN'] as $v) {
                if ($v !== null) {
                    $max = max($max, $v);
                }
            }
        }
        $max = max($max, 0.01);

        $rows = [];
        foreach ($facts as $key => $f) {
            $rows[] = $this->row($f, $key, $checkpoints, $last, $max, $buildKey, $unwindKey, $destKey, $refPrice, $step);
        }

        // Strip the internal 'key' the blade never sees.
        foreach (['build', 'unwind', 'dest'] as $k) {
            if (isset($summary[$k])) {
                unset($summary[$k]['key']);
            }
        }

        return new OiMigrationSide($label, $code, round($max, 2), $summary, $rows);
    }

    /**
     * @param  array<string, array<string, mixed>>  $facts
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function summarise(array $facts, array $checkpoints, int $last): array
    {
        $build = null;
        $unwind = null;
        $dest = null;
        foreach ($facts as $key => $f) {
            if ($f['doi'] > 0 && ($build === null || $f['doi'] > $facts[$build]['doi'])) {
                $build = $key;
            }
            if ($f['doi'] < 0 && ($unwind === null || $f['doi'] < $facts[$unwind]['doi'])) {
                $unwind = $key;
            }
            if ($f['currentRank'] === 1) {
                $dest = $key;
            }
        }

        $speed = $this->speed($build !== null ? $facts[$build] : null, $checkpoints, $last);

        $out = ['speed' => $speed];
        if ($build !== null) {
            $out['build'] = ['key' => $build, 'strike' => $this->strike($facts[$build]['strike']), 'delta' => $this->delta($facts[$build]['doi'])];
        } else {
            $out['build'] = null;
        }
        if ($unwind !== null) {
            $out['unwind'] = ['key' => $unwind, 'strike' => $this->strike($facts[$unwind]['strike']), 'delta' => $this->delta($facts[$unwind]['doi'])];
        } else {
            $out['unwind'] = null;
        }
        if ($dest !== null) {
            $out['dest'] = ['key' => $dest, 'strike' => $this->strike($facts[$dest]['strike']), 'note' => $this->destNote($facts[$dest], $checkpoints)];
        } else {
            $out['dest'] = null;
        }
        // The rotation narrative points at where capital now concentrates (the destination / rank 1),
        // not merely the biggest single gainer — a fresh far strike can out-build the destination.
        $moveTo = $dest ?? $build;
        $out['move'] = ($unwind !== null && $moveTo !== null)
            ? ['from' => $this->strike($facts[$unwind]['strike']), 'to' => $this->strike($facts[$moveTo]['strike'])]
            : null;

        return $out;
    }

    /**
     * How the destination's OI arrived: concentrated in one interval = sudden; spread = gradual.
     *
     * @param  array<string, mixed>|null  $dest
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function speed(?array $dest, array $checkpoints, int $last): array
    {
        if ($dest === null) {
            return ['label' => 'Flat', 'level' => 1, 'note' => 'no meaningful build in the window'];
        }

        $series = array_values(array_filter($dest['oiN'], fn ($v) => $v !== null));
        $totalGain = 0.0;
        $maxGain = 0.0;
        $maxAtIdx = null;
        $keys = array_keys(array_filter($dest['oiN'], fn ($v) => $v !== null));
        for ($i = 1; $i < count($series); $i++) {
            $g = $series[$i] - $series[$i - 1];
            if ($g > 0) {
                $totalGain += $g;
                if ($g > $maxGain) {
                    $maxGain = $g;
                    $maxAtIdx = $keys[$i];
                }
            }
        }
        $conc = $totalGain > 0 ? $maxGain / $totalGain : 0.0;

        // A rank flip of ≥2 places in a single interval is a rotation the trader felt as sudden.
        $ranks = $dest['ranks'];
        $flipAt = null;
        for ($i = 1; $i <= $last; $i++) {
            $prev = $ranks[$i - 1] ?? null;
            $cur = $ranks[$i] ?? null;
            if ($cur === 1 && $prev !== null && $prev - $cur >= 2) {
                $flipAt = $i;
            }
        }

        if ($flipAt !== null) {
            return ['label' => 'Sudden', 'level' => 3, 'note' => 'sharp rank flip at '.$this->label($checkpoints[$flipAt]->captured_at)];
        }
        if ($conc >= self::SUDDEN) {
            return ['label' => 'Sudden', 'level' => 3, 'note' => 'most of the build in one interval'.($maxAtIdx !== null ? ' near '.$this->label($checkpoints[$maxAtIdx]->captured_at) : '')];
        }
        if ($conc >= self::ACCEL) {
            return ['label' => 'Gradual', 'level' => 2, 'note' => 'built with a late push'];
        }

        return ['label' => 'Gradual', 'level' => 1, 'note' => 'steady accumulation'];
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function row(array $f, string $key, array $checkpoints, int $last, float $max, ?string $buildKey, ?string $unwindKey, ?string $destKey, ?float $refPrice, ?float $step): OiMigrationRow
    {
        $cells = [];
        foreach ($checkpoints as $i => $c) {
            $v = $f['oiN'][$i];
            if ($v === null) {
                $cells[] = ['v' => null, 'label' => '·', 'lead' => false, 'alpha' => 0.0, 'hot' => false];

                continue;
            }
            $t = min(1.0, $v / $max);
            $cells[] = [
                'v' => $v,
                // Raw-unit boards (MCX) are whole contracts — a decimal there is noise.
                'label' => number_format($v, $this->oiDiv === 1 ? 0 : 1),
                'lead' => ($f['ranks'][$i] ?? null) === 1,
                'alpha' => round(0.05 + 0.93 * ($t ** 0.85), 3),
                'hot' => $t > 0.5,
            ];
        }

        // Δ Rank
        $rankFrom = $f['rankFrom'];
        $currentRank = $f['currentRank'];
        if ($rankFrom === null) {
            $drankKind = 'new';
            $drankN = null;
        } elseif ($currentRank === null) {
            $drankKind = 'down';
            $drankN = null;
        } else {
            $diff = $rankFrom - $currentRank;
            $drankKind = $diff > 0 ? 'up' : ($diff < 0 ? 'down' : 'flat');
            $drankN = abs($diff) ?: null;
        }

        $tag = $key === $destKey ? 'dest'
            : ($rankFrom === null ? 'new'
            : ($key === $unwindKey ? 'left' : null));

        $enteredAt = $f['enteredAt'];
        $since = $enteredAt !== null ? $this->label($checkpoints[$enteredAt]->captured_at) : '—';
        $sinceFresh = $enteredAt !== null && $enteredAt > 0;

        $dcls = $f['doi'] > 0 ? ($rankFrom === null ? 'n' : 'g') : ($f['doi'] < 0 ? 'r' : 'flat');

        // Distance from the future price (the OIA's price line — no separate cash spot is captured).
        [$distance, $distanceSteps, $nearMoney] = $this->distanceFrom($f['strike'], $refPrice, $step);

        return new OiMigrationRow(
            rank: $currentRank,
            rankDisplay: $currentRank !== null ? (string) $currentRank : '—',
            strike: $this->strike($f['strike']),
            oi: $this->lakh($f['nowOi']),
            doi: $this->delta($f['doi']),
            dcls: $dcls,
            rankFrom: $rankFrom,
            drankKind: $drankKind,
            drankN: $drankN,
            since: $since,
            sinceFresh: $sinceFresh,
            tag: $tag,
            distance: $distance,
            distanceSteps: $distanceSteps,
            nearMoney: $nearMoney,
            rankHeld: $this->rankHeldText($f, $checkpoints, $last),
            cells: $cells,
            oiN: array_values($f['oiN']),
            ranks: array_values($f['ranks']),
            lead: $this->leadText($f, $checkpoints, $last),
            infer: $this->inferText($f, $key, $unwindKey, $destKey),
        );
    }

    /**
     * Signed distance of a strike from the future price, in points and in strike steps.
     *
     * @return array{0: string, 1: string, 2: bool} [points, steps, nearMoney]
     */
    private function distanceFrom(float $strike, ?float $refPrice, ?float $step): array
    {
        if ($refPrice === null) {
            return ['—', '', false];
        }
        $d = $strike - $refPrice;
        $points = ($d >= 0 ? '+' : '−').$this->strike(abs($d));

        if ($step === null || $step <= 0) {
            return [$points, '', abs($d) < 1];
        }
        $steps = (int) round($d / $step);
        $near = abs($steps) <= 1;
        $stepsLabel = $steps === 0 ? 'ATM' : abs($steps).' '.($steps > 0 ? '↑' : '↓');

        return [$points, $stepsLabel, $near];
    }

    /**
     * How long the strike has held its CURRENT rank, measured from the sampled checkpoints
     * (checkpoint-resolution): walk back from now while the rank is unchanged.
     *
     * @param  array<string, mixed>  $f
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function rankHeldText(array $f, array $checkpoints, int $last): string
    {
        $current = $f['ranks'][$last] ?? null;
        if ($current === null) {
            return '—';
        }
        $start = $last;
        for ($i = $last - 1; $i >= 0; $i--) {
            if (($f['ranks'][$i] ?? null) === $current) {
                $start = $i;
            } else {
                break;
            }
        }
        $mins = $this->ist($checkpoints[$start]->captured_at)->diffInMinutes($this->ist($checkpoints[$last]->captured_at));
        $prefix = $start === 0 ? '≥' : '';

        return $prefix.$this->duration((int) $mins);
    }

    private function duration(int $mins): string
    {
        if ($mins < 1) {
            return '<1m';
        }
        if ($mins < 60) {
            return $mins.'m';
        }
        if ($mins < 1440) {
            return intdiv($mins, 60).'h '.($mins % 60).'m';
        }

        return round($mins / 1440).'d';   // multi-day (daily-close) holds read in days
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function leadText(array $f, array $checkpoints, int $last): string
    {
        $ranks = $f['ranks'];
        // Find the contiguous rank-1 run touching 'now', else the last rank-1 run.
        $runStart = null;
        $runEnd = null;
        foreach ($ranks as $i => $r) {
            if ($r === 1) {
                if ($runStart === null) {
                    $runStart = $i;
                }
                $runEnd = $i;
            } elseif ($runEnd !== null && $runEnd < $last) {
                // keep scanning; a later run overrides
            }
        }
        if ($runStart === null) {
            return 'Never led';
        }
        $from = $this->label($checkpoints[$runStart]->captured_at);
        if ($runEnd === $last) {
            return "Leading since <b>{$from}</b>";
        }
        $to = $this->label($checkpoints[$runEnd]->captured_at);

        return "Led <b>{$from}–{$to}</b>";
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function inferText(array $f, string $key, ?string $unwindKey, ?string $destKey): string
    {
        if ($f['rankFrom'] === null && $f['doi'] > 0) {
            return '<b>Fresh writing</b> ('.$this->delta($f['doi']).') — no matching unwind in view. New capital, not a roll.';
        }
        if ($key === $destKey && $unwindKey !== null && $f['doi'] > 0) {
            return 'Where capital now concentrates — consistent with a roll in from '.$this->strike((float) $unwindKey).' (inferred).';
        }
        if ($key === $unwindKey && $destKey !== null) {
            return 'Largest unwind — capital shed here, consistent with a roll toward '.$this->strike((float) $destKey).' (inferred).';
        }
        if ($f['doi'] > 0) {
            return 'Independent build ('.$this->delta($f['doi']).') — no matching unwind nearby.';
        }
        if ($f['doi'] < 0) {
            return 'Thinning out ('.$this->delta($f['doi']).') — capital leaving this strike.';
        }

        return 'Broadly flat — moved on others\' rank changes, not its own.';
    }

    /**
     * @param  array<string, mixed>  $dest
     * @param  list<object{id: int, captured_at: CarbonImmutable}>  $checkpoints
     */
    private function destNote(array $dest, array $checkpoints): string
    {
        $ranks = $dest['ranks'];
        $sinceIdx = null;
        for ($i = count($ranks) - 1; $i >= 0; $i--) {
            if (($ranks[$i] ?? null) === 1) {
                $sinceIdx = $i;
            } else {
                break;
            }
        }
        if ($sinceIdx === null) {
            return 'current top strike';
        }

        return 'holds Rank 1 since '.$this->label($checkpoints[$sinceIdx]->captured_at);
    }

    private function empty(string $underlying, ?string $expiry, string $reason): OiMigrationView
    {
        return new OiMigrationView(false, $underlying, $expiry, '', '', [], null, null, emptyReason: $reason);
    }

    private function ist(mixed $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at)->setTimezone('Asia/Kolkata');
    }

    private function key(float $strike): string
    {
        return rtrim(rtrim(number_format($strike, 2, '.', ''), '0'), '.');
    }

    private function strike(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }

    /**
     * Pick the OI unit from the board's own magnitude. Index options carry millions of contracts
     * (NIFTY ~11.5M at the leader), MCX commodities carry hundreds (GOLD ~1,300) — roughly four
     * orders of magnitude apart. A fixed lakh divisor renders every GOLD cell, delta and summary
     * as "0.0L", which made the heatmap unusable on exactly the instruments traded on MCX.
     */
    private function calibrateOiScale(int $maxOi): void
    {
        [$this->oiDiv, $this->oiUnit] = match (true) {
            $maxOi >= 1_000_000 => [100000, 'L'],
            $maxOi >= 10_000 => [1000, 'K'],
            default => [1, ''],
        };
    }

    private function lakh(int $oi): string
    {
        return number_format($oi / $this->oiDiv, $this->oiDiv === 1 ? 0 : 1).$this->oiUnit;
    }

    private function delta(int $oi): string
    {
        if ($oi === 0) {
            return '0';
        }
        $sign = $oi > 0 ? '+' : '−';

        return $sign.number_format(abs($oi) / $this->oiDiv, $this->oiDiv === 1 ? 0 : 1).$this->oiUnit;
    }
}
