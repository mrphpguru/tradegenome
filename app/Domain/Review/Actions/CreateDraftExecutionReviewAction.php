<?php

namespace App\Domain\Review\Actions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;

final class CreateDraftExecutionReviewAction
{
    public function __invoke(StrategyExecution $execution): ExecutionReview
    {
        return ExecutionReview::query()->firstOrCreate(
            ['strategy_execution_id' => $execution->id],
            [
                'user_id' => $execution->user_id,
                'strategy_version_id' => $execution->strategy_version_id,
                'status' => ExecutionReviewStatus::Draft->value,
            ],
        );
    }
}
