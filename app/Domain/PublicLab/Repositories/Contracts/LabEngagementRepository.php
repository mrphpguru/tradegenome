<?php

namespace App\Domain\PublicLab\Repositories\Contracts;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Enums\LabCommentStatus;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabComment;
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

    /** The visitor's own open requests with their place in the line (1 = next), most recent first. @return list<array{request: LabTestRequest, position: int}> */
    public function myRequests(string $visitor): array;

    /** The tested request behind a published strategy page, if a request led to it. */
    public function requestFor(string $strategyKey): ?LabTestRequest;

    /** @return Collection<int, LabTestRequest> newest first */
    public function recentlyTested(int $limit = 5): Collection;

    /** Owner only: move a request along; a tested one points at the strategy page it led to. */
    public function setRequestStatus(int $requestId, LabRequestStatus $status, ?string $strategyKey = null): void;

    /** Owner only: every request, open ones first, most votes first. @return Collection<int, LabTestRequest> */
    public function allRequests(int $limit = 200): Collection;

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

    public function answerChallenge(string $replayKey, string $visitor, ChallengeChoice $choice, ?float $stopMult = null, ?float $outcomeR = null, ?float $ruleR = null): void;

    /** The visitor's "Would you take it?" score: calls with a known answer, right calls, R of the trades taken (own stops). @return array{calls: int, right: int, taken: int, taken_r: float} */
    public function challengeScore(string $visitor): array;

    /** @return array{total: int, take_pct: ?float} */
    public function challengeCrowd(string $replayKey): array;

    public function challengeAnswered(string $replayKey, string $visitor): bool;

    public function flagRule(string $strategyKey, string $version, string $step, string $sourceSays, ?string $videoTime, ?string $creditName, string $visitor): LabRuleFlag;

    /** @return Collection<int, LabRuleFlag> newest first */
    public function flags(string $strategyKey): Collection;

    public function postComment(string $strategyKey, ?int $entryMs, string $body, ?string $name, string $visitor): LabComment;

    /** @return Collection<int, LabComment> shown comments, most helpful then newest; entryMs null = the strategy's own */
    public function comments(string $strategyKey, ?int $entryMs, int $limit = 50): Collection;

    /** @return Collection<int, LabComment> the newest shown comments on any trade of this strategy */
    public function tradeComments(string $strategyKey, int $limit = 10): Collection;

    /** @return array{strategy: int, trades: int, by_trade: array<int, int>} shown comment counts */
    public function commentCounts(string $strategyKey): array;

    /** false when this visitor already marked it that way, or it is not shown */
    public function markComment(int $commentId, string $kind, string $visitor): bool;

    /** @return Collection<int, LabComment> newest first, every status (owner's review page) */
    public function commentsForReview(?string $status, int $limit = 100): Collection;

    public function setCommentStatus(int $commentId, LabCommentStatus $status): void;
}
