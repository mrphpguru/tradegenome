<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\OiMigrationView;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainPatternOccurrence;
use App\Domain\MarketData\Patterns\PatternLibrary;

/**
 * Evaluates a frame against the pattern library and records each match with its
 * realized forward outcome (MD-3 Phase 4C). Idempotent per (instrument, capture,
 * pattern) — re-running updates outcomes as the session's close return finalizes.
 */
final class PatternDetection
{
    public function __construct(
        private readonly PatternLibrary $library,
        private readonly CommentaryValidation $validation,
    ) {}

    /** @return array<int, \App\Domain\MarketData\Patterns\PatternDefinition> */
    public function detect(OiMigrationView $view): array
    {
        return array_values(array_filter($this->library->all(), fn ($def) => $def->matches($view)));
    }

    public function record(string $instrument, OptionChainCapture $capture, OiMigrationView $view): int
    {
        $matched = $this->detect($view);
        if ($matched === []) {
            return 0;
        }

        $fwd = $this->validation->forwardReturns($instrument, $capture);
        $tradeDate = $capture->captured_at->timezone('Asia/Kolkata')->toDateString();

        foreach ($matched as $def) {
            OptionChainPatternOccurrence::updateOrCreate(
                ['instrument' => $instrument, 'capture_id' => $capture->id, 'pattern_name' => $def->name],
                [
                    'trade_date' => $tradeDate,
                    'captured_at' => $capture->captured_at,
                    'direction' => $def->direction,
                    'confidence' => $view->score->meter,
                    'ret_30m' => $fwd['ret30'],
                    'ret_close' => $fwd['retClose'],
                    'mfe' => $fwd['mfe'],
                    'mae' => $fwd['mae'],
                    'result' => $this->validation->resultFor($def->direction, $fwd['retClose']),
                ],
            );
        }

        return count($matched);
    }
}
