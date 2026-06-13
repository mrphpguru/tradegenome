<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\LeaderboardRow;
use App\Domain\Validation\Models\Influencer;
use Carbon\CarbonImmutable;

/**
 * Ranks influencers by validated performance over a window (Validation context). Pure
 * orchestration over ValidationReportBuilder (V3+V4) — no new scoring/metrics. Answers, at
 * a glance, "is the data interesting?" before any dashboard investment. Influencers below
 * the minimum scored-sample threshold are excluded so a 2-call fluke can't top the board.
 */
final class ValidationLeaderboard
{
    public const SORTS = ['pf', 'win', 'calls'];

    public function __construct(private readonly ValidationReportBuilder $builder) {}

    /**
     * @return LeaderboardRow[]  sorted best-first
     */
    public function build(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $horizonDays,
        string $sort = 'pf',
        int $minScoredCalls = 1,
    ): array {
        $influencers = Influencer::query()
            ->whereHas('calls', fn ($q) => $q->whereBetween('called_at', [$from, $to]))
            ->get();

        $rows = [];
        foreach ($influencers as $influencer) {
            $report = $this->builder->build($influencer, $from, $to, $horizonDays);
            $metrics = $report->score->overall;
            if ($metrics->sample < $minScoredCalls) {
                continue;
            }
            $rows[] = new LeaderboardRow(
                handle: $influencer->handle,
                name: $influencer->name ?: $influencer->handle,
                profitFactor: $metrics->profitFactor,
                winRate: $metrics->winRate,
                scoredCalls: $metrics->sample,
                totalCalls: $report->totalCalls,
                confidence: $metrics->confidence,
            );
        }

        usort($rows, $this->comparator($sort));

        return $rows;
    }

    private function comparator(string $sort): callable
    {
        return match ($sort) {
            'win' => fn (LeaderboardRow $a, LeaderboardRow $b) => [$b->winRate ?? -1, $b->scoredCalls] <=> [$a->winRate ?? -1, $a->scoredCalls],
            'calls' => fn (LeaderboardRow $a, LeaderboardRow $b) => $b->scoredCalls <=> $a->scoredCalls,
            // 'pf' (default): a null profit factor means no losses (all wins) → ranks top.
            default => fn (LeaderboardRow $a, LeaderboardRow $b) => [$b->profitFactor ?? PHP_FLOAT_MAX, $b->scoredCalls] <=> [$a->profitFactor ?? PHP_FLOAT_MAX, $a->scoredCalls],
        };
    }
}
