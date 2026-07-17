<?php

namespace App\Console\Commands;

use App\Domain\Analyst\OptionsIntelligence\OptionStructureReplay;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Internal calibration sweep for the Options Intelligence Analyst's salience bar (OIA-2).
 * Replays every dense session in the warehouse at a given threshold set and reports how much
 * the analyst would say per session — so the bar can be tuned to read like an analyst across
 * sessions, not just one. Not a trader surface; the trader surface is /admin/analyst.
 */
class AnalystCalibrateCommand extends Command
{
    protected $signature = 'analyst:calibrate
        {--days=14 : Lookback window in days}
        {--min-minutes=100 : Only sessions with at least this many captured minutes}
        {--underlying=* : Restrict to these underlyings (default: all)}
        {--lead=5.0 : Lead-margin %% for a new #1 wall}
        {--atm=2.0 : ATM net-move in strike steps}
        {--cross=0.1 : Spot wall-cross buffer %% of spot}
        {--min-oi=0 : Ignore walls below this OI}';

    protected $description = 'Sweep the OIA salience bar across warehouse sessions and report utterance counts.';

    public function handle(): int
    {
        $analyst = new OptionStructureReplay(
            leadMarginPct: (float) $this->option('lead'),
            minWallOi: (int) $this->option('min-oi'),
            atmMoveSteps: (float) $this->option('atm'),
            crossBufferPct: (float) $this->option('cross'),
        );

        $sessions = $this->sessions();
        if ($sessions->isEmpty()) {
            $this->warn('No sessions matched.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Thresholds: lead=%s%%  atm=%s steps  cross=%s%%  min-oi=%s',
            $this->option('lead'), $this->option('atm'), $this->option('cross'), $this->option('min-oi')));

        $rows = [];
        $byUnderlying = [];
        foreach ($sessions as $s) {
            $r = $analyst->forSession($s->underlying, $s->d);
            $counts = ['put_wall_change' => 0, 'call_wall_change' => 0, 'atm_shift' => 0, 'spot_cross_put' => 0, 'spot_cross_call' => 0];
            foreach ($r->utterances as $u) {
                $counts[$u->event] = ($counts[$u->event] ?? 0) + 1;
            }
            $rows[] = [$s->d, $s->underlying, $r->minutesObserved, $r->spokenCount(),
                $counts['put_wall_change'], $counts['call_wall_change'], $counts['atm_shift'],
                $counts['spot_cross_put'] + $counts['spot_cross_call']];
            $byUnderlying[$s->underlying][] = $r->spokenCount();
        }

        $this->table(['date', 'underlying', 'mins', 'spoke', 'putW', 'callW', 'atm', 'cross'], $rows);

        $summary = [];
        foreach ($byUnderlying as $u => $counts) {
            sort($counts);
            $summary[] = [$u, count($counts), min($counts), $this->median($counts), max($counts),
                round(array_sum($counts) / count($counts), 1)];
        }
        $this->info('Per-underlying spoke/session (want an analyst-like handful, dominated by wall changes):');
        $this->table(['underlying', 'sessions', 'min', 'median', 'max', 'mean'], $summary);

        $all = array_merge(...array_values($byUnderlying));
        sort($all);
        $this->info(sprintf('OVERALL spoke/session — median %s, max %s, over %d sessions.',
            $this->median($all), max($all), count($all)));

        return self::SUCCESS;
    }

    /** @return Collection<int, object{underlying: string, d: string, mins: int}> */
    private function sessions()
    {
        $q = OptionChainCapture::query()
            ->selectRaw('underlying, DATE(captured_at) d, COUNT(DISTINCT captured_at) mins')
            ->whereIn('source', ['kotak', 'smartapi'])
            ->where('captured_at', '>=', now()->subDays((int) $this->option('days'))->startOfDay())
            ->groupBy('underlying', DB::raw('DATE(captured_at)'))
            ->havingRaw('mins >= ?', [(int) $this->option('min-minutes')])
            ->orderBy('d', 'desc')
            ->orderBy('underlying');

        $only = (array) $this->option('underlying');
        if ($only !== []) {
            $q->whereIn('underlying', $only);
        }

        return $q->get();
    }

    /** @param  list<int>  $sorted */
    private function median(array $sorted): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0;
        }
        $mid = intdiv($n, 2);

        return $n % 2 ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2;
    }
}
