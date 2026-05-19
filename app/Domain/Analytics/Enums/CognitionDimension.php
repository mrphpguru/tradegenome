<?php

namespace App\Domain\Analytics\Enums;

/**
 * The cognition axis that a CognitionMismatchReportRow is splitting on.
 *
 * - FollowedPlan / DominantEmotion / ConfidenceBefore: bucketed by the
 *   value of the corresponding review-version field; one row per value
 *   actually present in the dataset.
 * - PerceptionMismatch: named cross-source cohorts that compare a
 *   cognition field against an observed behavior signal (e.g. trader
 *   claimed they followed plan but an averaged_loser signal fired).
 */
enum CognitionDimension: string
{
    case FollowedPlan       = 'followed_plan';
    case DominantEmotion    = 'dominant_emotion';
    case ConfidenceBefore   = 'confidence_before';
    case PerceptionMismatch = 'perception_mismatch';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
