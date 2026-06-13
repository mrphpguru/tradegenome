<?php

namespace App\Console\Commands;

use App\Domain\Validation\Services\ValidationLeaderboard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Ranks influencers by validated performance (Validation context) — the quick "is the data
 * interesting?" view before any dashboard. Read-only orchestration over the report builder.
 */
class ValidationLeaderboardCommand extends Command
{
    protected $signature = 'validation:leaderboard
        {--from= : Window start Y-m-d (default 6 months ago)}
        {--to= : Window end Y-m-d (default today)}
        {--horizon=5 : Scoring horizon in days}
        {--sort=pf : Rank by pf|win|calls}
        {--min-calls=1 : Minimum scored calls to appear}';

    protected $description = 'Rank influencers by validated performance (Validation context).';

    public function handle(ValidationLeaderboard $leaderboard): int
    {
        $sort = strtolower((string) $this->option('sort'));
        if (! in_array($sort, ValidationLeaderboard::SORTS, true)) {
            $this->error("Invalid --sort [{$sort}] — use pf|win|calls.");

            return self::FAILURE;
        }

        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::now();
        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : $to->subMonths(6);

        $rows = $leaderboard->build($from, $to, (int) $this->option('horizon'), $sort, (int) $this->option('min-calls'));

        if ($rows === []) {
            $this->warn('No influencers meet the minimum scored-calls threshold in this window.');

            return self::SUCCESS;
        }

        $pct = fn (?float $v) => $v === null ? '—' : $v.'%';
        $num = fn (?float $v) => $v === null ? '—' : (string) $v;

        $table = [];
        foreach ($rows as $i => $row) {
            $table[] = [$i + 1, $row->name, $num($row->profitFactor), $pct($row->winRate), $row->scoredCalls, $row->confidence->label()];
        }

        $this->line("Validation leaderboard · {$from->toDateString()} → {$to->toDateString()} · horizon {$this->option('horizon')}d · by {$sort}");
        $this->table(['Rank', 'Influencer', 'PF', 'Win%', 'Calls', 'Confidence'], $table);
        $this->line('Calls = scored sample behind the metrics; Confidence reflects that sample size.');

        return self::SUCCESS;
    }
}
