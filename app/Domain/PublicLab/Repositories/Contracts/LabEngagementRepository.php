<?php

namespace App\Domain\PublicLab\Repositories\Contracts;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Models\LabPrediction;
use App\Domain\PublicLab\Models\LabRuleFlag;
use App\Domain\PublicLab\Models\LabTestRequest;
use Illuminate\Support\Collection;

/**
 * Anonymous visitors' actions on the public lab (doc 111 §3). Not trading data and not per-user data: rows are keyed
 * by a visitor hash (Support\Visitor), so the user_id scoping rule does not apply here.
 */
interface LabEngagementRepository
{
    /** @return Collection<int, LabTestRequest> most voted first */
    public function requestQueue(int $limit = 20): Collection;

    public function submitRequest(string $url, string $visitor, ?string $creditName): LabTestRequest;

    /** false when this visitor already voted for it */
    public function vote(int $requestId, string $visitor): bool;

    /** @return list<int> request ids this visitor voted for */
    public function votedBy(string $visitor): array;

    /** A visitor guesses once per strategy page; later guesses are ignored. */
    public function predict(string $strategyKey, string $visitor, bool $holdsUp, ?string $winBand): LabPrediction;

    public function predictionOf(string $strategyKey, string $visitor): ?LabPrediction;

    /** @return list<string> strategy keys this visitor has guessed (their results are shown, others stay locked) */
    public function guessedBy(string $visitor): array;

    /** @return array{total: int, holds_up_pct: ?float} */
    public function predictionCrowd(string $strategyKey): array;

    public function answerChallenge(string $replayKey, string $visitor, ChallengeChoice $choice): void;

    /** @return array{total: int, take_pct: ?float} */
    public function challengeCrowd(string $replayKey): array;

    public function flagRule(string $strategyKey, string $version, string $step, string $sourceSays, ?string $videoTime, ?string $creditName, string $visitor): LabRuleFlag;

    /** @return Collection<int, LabRuleFlag> newest first */
    public function flags(string $strategyKey): Collection;
}
