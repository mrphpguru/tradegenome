<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;

/** "Would you take it?" (doc 111 §3.1): the visitor's first answer on a replay; returns the crowd's split. */
final class RecordChallengeAnswer
{
    public function __construct(private readonly LabEngagementRepository $lab) {}

    /** @return array{total: int, take_pct: ?float} */
    public function __invoke(string $replayKey, string $visitor, ChallengeChoice $choice, ?float $stopMult = null, ?float $outcomeR = null, ?float $ruleR = null): array
    {
        $this->lab->answerChallenge($replayKey, $visitor, $choice, $stopMult, $outcomeR, $ruleR);

        return $this->lab->challengeCrowd($replayKey);
    }
}
