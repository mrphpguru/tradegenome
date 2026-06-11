<?php

namespace App\Domain\MarketData\Services\Commentary;

use App\Domain\MarketData\DTOs\CommentaryResult;
use App\Domain\MarketData\DTOs\OiMigrationView;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;

/**
 * Persists a commentary snapshot per instrument + capture (MD-3 Phase 2). Idempotent
 * on (instrument, capture_id) — re-running for the same latest capture won't duplicate.
 */
final class CommentarySnapshotRecorder
{
    public function record(OiMigrationView $view, CommentaryResult $result): OptionChainCommentarySnapshot
    {
        return OptionChainCommentarySnapshot::firstOrCreate(
            ['instrument' => $view->instrument, 'capture_id' => $view->currentCaptureId],
            [
                'trade_date' => $view->currentAt->toDateString(),
                'headline' => $result->headline,
                'summary' => $result->summary,
                'confidence' => $result->confidence,
                'bull_score' => $view->score->bull,
                'bear_score' => $view->score->bear,
            ],
        );
    }
}
