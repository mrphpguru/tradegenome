<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Contracts\ValidationScorecard;
use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\DTOs\ValidationReport;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Models\Influencer;
use Carbon\CarbonImmutable;

/**
 * Assembles a Mode-B ValidationReport (Validation context) by orchestrating existing
 * components ONLY: score each of an influencer's calls in the window via CallScoringService
 * (V3), roll them up via ValidationScorecard (V4). No new scoring/metrics/persistence — pure
 * wiring, so the report answers "does this influencer appear to have an edge?" from real code.
 */
final class ValidationReportBuilder
{
    public function __construct(
        private readonly CallScoringService $scoring,
        private readonly ValidationScorecard $scorecard,
    ) {}

    public function build(
        Influencer $influencer,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $horizonDays,
        ?Granularity $granularity = null,
    ): ValidationReport {
        $calls = $influencer->calls()
            ->whereBetween('called_at', [$from, $to])
            ->orderBy('called_at')
            ->get();

        $outcomes = $calls
            ->map(fn ($call) => $this->scoring->scoreCall($call, $horizonDays, $granularity))
            ->all();

        $score = $this->scorecard->build($influencer->name ?: $influencer->handle, $outcomes);

        return new ValidationReport(
            influencer: $influencer->name ?: $influencer->handle,
            from: $from,
            to: $to,
            horizonDays: $horizonDays,
            score: $score,
            totalCalls: $calls->count(),
            scoredCalls: count(array_filter($outcomes, fn (CallOutcome $o) => $o->outcome->scored())),
            pendingCalls: count(array_filter($outcomes, fn (CallOutcome $o) => $o->outcome === Outcome::Pending)),
            generatedAt: CarbonImmutable::now(),
        );
    }
}
