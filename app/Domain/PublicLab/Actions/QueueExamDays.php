<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\ExamDays;
use App\Domain\PublicLab\Support\StrategyFamily;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\TestRunWake;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Asks Sentinel for the trades of a final exam a version already sat, for it and the version it was compared with. Only
 * exam days a finished search has used: a version that sat no exam gets none, so the hidden months stay hidden.
 */
final class QueueExamDays
{
    /** @return int how many runs were queued */
    public function __invoke(LabRuleDraft $draft, ?User $by = null): int
    {
        $x = ExamDays::sat($draft, StrategyFamily::of($draft)) ?? throw new InvalidArgumentException('This version has not sat a final exam.');

        return DB::transaction(function () use ($x, $by) {
            $made = 0;
            foreach (array_filter([$x['me'], $x['other']]) as $d) {
                StrategyVersion::whereKey($d->strategy_version_id)->lockForUpdate()->first();  // pressed twice: the second press finds the first one's run
                $run = ExamDays::run($d, $x['from'], $x['to']);
                if ($run && $run->status !== TestRunStatus::Failed) {
                    continue;
                }
                StrategyTestRun::create(['strategy_version_id' => $d->strategy_version_id, 'market' => $d->ir['market'], 'period' => 'custom', 'kind' => StrategyTestRun::EXAM,
                    'from_date' => $x['from'], 'to_date' => $x['to'], 'status' => TestRunStatus::Queued, 'requested_by' => $by?->id]);
                $made++;
            }
            if ($made) {
                TestRunWake::ring();
            }

            return $made;
        });
    }
}
