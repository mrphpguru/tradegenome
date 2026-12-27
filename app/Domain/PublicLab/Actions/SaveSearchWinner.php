<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\ExamDays;
use App\Domain\PublicLab\Support\StrategyFamily;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The winner of a search as the strategy's next version, with its own backtest queued so it stands beside the others. */
final class SaveSearchWinner
{
    public function __construct(private readonly SaveBuiltRule $save, private readonly DecideRuleDraft $decide, private readonly QueueTestRun $test, private readonly QueueExamDays $exam) {}

    public function __invoke(StrategySearch $search, LabRuleDraft $from, ?User $by = null): LabRuleDraft
    {
        $choice = $search->winner() ?? throw new InvalidArgumentException('This search found no better version.');

        return DB::transaction(function () use ($search, $from, $by, $choice) {
            $search = StrategySearch::whereKey($search->id)->lockForUpdate()->first();
            $made = $search->saved_version_id ? LabRuleDraft::where('strategy_version_id', $search->saved_version_id)->whereNull('archived_at')->first() : null;
            if ($made) {
                return $made;
            }
            $ir = SearchSpace::rule($from->ir, $search->plan['settings'], $choice);
            if (isset($from->ir['position']['template']) && count($ir['position']['legs']) === count($from->ir['position']['legs'])) {
                $ir['position']['template'] = $from->ir['position']['template'];
            }
            $draft = ($this->save)($ir, $from);
            $version = $this->decide->approve($draft, $by, 'Found by a search from version '.$from->version->version_number);
            $search->update(['saved_version_id' => $version->id]);
            ($this->test)($version, $search->market, 'all', $by);
            $new = $draft->fresh('version');
            if (ExamDays::sat($new, StrategyFamily::of($new))) {
                ($this->exam)($new, $by);
            }

            return $draft->fresh();
        });
    }
}
