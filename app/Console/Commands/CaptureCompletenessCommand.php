<?php

namespace App\Console\Commands;

use App\Domain\MarketData\DTOs\CaptureCompletenessScore;
use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use App\Domain\MarketData\Services\CaptureCompletenessScorer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * MSC-0 Workstream 1 — score forward option-chain capture completeness and persist the
 * daily rollup (Gate 0 evidence). Scheduled after the MCX close. Idempotent per
 * (trade_date, underlying). Any unhealthy trading-day row is logged at warning level —
 * the alerting seam (a log channel / notifier can subscribe). Never fails the scheduler.
 */
class CaptureCompletenessCommand extends Command
{
    protected $signature = 'capture:completeness
        {--date= : Trading day to score (Y-m-d, IST); defaults to today}
        {--days=1 : Score this many trailing days ending at --date}';

    protected $description = 'Score + persist daily forward-capture completeness (MSC-0 Gate 0).';

    public function handle(CaptureCompletenessScorer $scorer): int
    {
        $end = $this->option('date')
            ? CarbonImmutable::parse($this->option('date'), 'Asia/Kolkata')->startOfDay()
            : CarbonImmutable::now('Asia/Kolkata')->startOfDay();

        $days = max(1, (int) $this->option('days'));
        $unhealthy = 0;

        for ($i = 0; $i < $days; $i++) {
            $date = $end->subDays($i);
            if ($date->isWeekend()) {
                continue; // exchange holidays are not modelled; weekends are skipped outright
            }

            foreach ($scorer->scoreDay($date) as $score) {
                $this->persist($score);
                $this->report($score);
                if (! $score->healthy) {
                    $unhealthy++;
                }
            }
        }

        if ($unhealthy > 0) {
            $this->warn("{$unhealthy} unhealthy (underlying, day) rows — capture continuity not yet met.");
        } else {
            $this->info('All scored rows healthy.');
        }

        return self::SUCCESS;
    }

    private function persist(CaptureCompletenessScore $s): void
    {
        $attrs = [
            'session' => $s->session,
            'expected_slots' => $s->expectedSlots,
            'actual_slots' => $s->actualSlots,
            'score' => $s->score,
            'status_ok' => $s->statusMix['ok'],
            'status_partial' => $s->statusMix['partial'],
            'status_failed' => $s->statusMix['failed'],
            'leg_count_min' => $s->legCountMin,
            'baseline_present' => $s->baselinePresent,
            'healthy' => $s->healthy,
        ];

        // whereDate (not updateOrCreate's exact where) because the `date` cast stores
        // '00:00:00', which an exact trade_date match would miss — same gotcha as the
        // daily baseline recorder. Keeps the upsert idempotent under the unique key.
        $existing = CaptureCompletenessDaily::query()
            ->whereDate('trade_date', $s->tradeDate)
            ->where('underlying', $s->underlying)
            ->first();

        if ($existing !== null) {
            $existing->update($attrs);

            return;
        }

        CaptureCompletenessDaily::create($attrs + [
            'trade_date' => $s->tradeDate,
            'underlying' => $s->underlying,
        ]);
    }

    private function report(CaptureCompletenessScore $s): void
    {
        $line = sprintf(
            '  %s %-11s %3d/%-3d  score=%.2f  ok=%d part=%d fail=%d  legsMin=%s  baseline=%s  %s',
            $s->tradeDate, $s->underlying, $s->actualSlots, $s->expectedSlots, $s->score,
            $s->statusMix['ok'], $s->statusMix['partial'], $s->statusMix['failed'],
            $s->legCountMin ?? '—', $s->baselinePresent ? 'y' : 'n', $s->healthy ? 'OK' : 'INCOMPLETE',
        );
        $this->line($line);

        if (! $s->healthy) {
            Log::warning('capture.completeness.unhealthy', [
                'trade_date' => $s->tradeDate, 'underlying' => $s->underlying, 'session' => $s->session,
                'score' => $s->score, 'actual' => $s->actualSlots, 'expected' => $s->expectedSlots,
                'status_failed' => $s->statusMix['failed'], 'baseline_present' => $s->baselinePresent,
            ]);
        }
    }
}
