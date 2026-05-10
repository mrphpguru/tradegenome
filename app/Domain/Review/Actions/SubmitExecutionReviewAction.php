<?php

namespace App\Domain\Review\Actions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\DTOs\ExecutionReviewData;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SubmitExecutionReviewAction
{
    public function __invoke(StrategyExecution $execution, ExecutionReviewData $data): ExecutionReview
    {
        $this->validate($data);

        return DB::transaction(function () use ($execution, $data): ExecutionReview {
            $review = ExecutionReview::query()->firstOrCreate(
                ['strategy_execution_id' => $execution->id],
                [
                    'user_id' => $execution->user_id,
                    'strategy_version_id' => $execution->strategy_version_id,
                    'journal_entry_id' => $data->journalEntryId,
                    'status' => ExecutionReviewStatus::Draft->value,
                ],
            );

            if ($data->journalEntryId !== null && $review->journal_entry_id === null) {
                $review->journal_entry_id = $data->journalEntryId;
            }

            $nextVersionNumber = ((int) $review->versions()->max('version_number')) + 1;

            $version = ExecutionReviewVersion::query()->create(array_merge(
                [
                    'execution_review_id' => $review->id,
                    'version_number' => $nextVersionNumber,
                ],
                $data->versionAttributes(),
            ));

            $review->forceFill([
                'current_version_id' => $version->id,
                'status' => $nextVersionNumber === 1
                    ? ExecutionReviewStatus::Submitted->value
                    : ExecutionReviewStatus::Revised->value,
                'first_submitted_at' => $review->first_submitted_at ?? $version->submitted_at,
                'last_submitted_at' => $version->submitted_at,
            ])->save();

            return $review->refresh();
        });
    }

    private function validate(ExecutionReviewData $data): void
    {
        foreach ($this->scoreFields($data) as $field => $value) {
            if ($value === null) {
                continue;
            }

            if ($value < 1 || $value > 5) {
                throw new InvalidArgumentException("Review score [{$field}] must be between 1 and 5.");
            }
        }

        if ($data->signalResponses !== null && ! array_is_list($data->signalResponses)) {
            throw new InvalidArgumentException('Signal responses must be a list.');
        }
    }

    private function scoreFields(ExecutionReviewData $data): array
    {
        return [
            'confidence_before_trade' => $data->confidenceBeforeTrade,
            'confidence_after_trade' => $data->confidenceAfterTrade,
            'execution_quality_score' => $data->executionQualityScore,
            'discipline_score' => $data->disciplineScore,
            'emotion_intensity' => $data->emotionIntensity,
        ];
    }
}
