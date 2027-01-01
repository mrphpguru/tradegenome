<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use InvalidArgumentException;

/**
 * The owner's stage decision on a rule version and market (mockup 115, phase 2): start paper trading once the official
 * test has run on that market (a verdict is not required: owner 11 Dec, no minimum before paper), or pause it.
 */
final class ChangeStrategyStage
{
    public function __invoke(StrategyVersion $version, string $market, StrategyStage $to, ?User $by = null, ?string $note = null): StrategyStageChange
    {
        \App\Domain\PublicLab\Support\ExamWindow::forget();  // split-guard-1: paper scores the exam days, so the page sees them from now
        if (! is_array($version->ir) || ! $version->ir_hash) {
            throw new InvalidArgumentException('This version has no rule blocks.');
        }
        $now = StrategyStageChange::current($version->id, $market)?->stage;
        if ($now === $to) {
            throw new InvalidArgumentException('It is already '.mb_strtolower($to->label()).'.');
        }
        if ($to === StrategyStage::Paper && ! StrategyTestRun::where('strategy_version_id', $version->id)->where('market', $market)
            ->where('kind', StrategyTestRun::OFFICIAL)->where('status', TestRunStatus::Done->value)->exists()) {
            throw new InvalidArgumentException('Run the official test (All our data) on this market first.');
        }
        if ($to === StrategyStage::Paused && $now !== StrategyStage::Paper) {
            throw new InvalidArgumentException('It is not on paper.');
        }

        return StrategyStageChange::create(['strategy_version_id' => $version->id, 'market' => $market, 'stage' => $to,
            'note' => $note, 'decided_by' => $by?->id]);
    }
}
