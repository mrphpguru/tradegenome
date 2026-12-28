<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use Illuminate\Console\Command;

/**
 * Sentinel's read of the owner's stage decisions (mockup 115, phase 2): JSON list of every rule version and market whose
 * current stage is not paused, with the rule's export file. Sentinel's runner trades the "paper" ones on paper.
 */
class StrategyStagesCommand extends Command
{
    protected $signature = 'strategy:stages';

    protected $description = 'Current stage of every block-rule version per market, for Sentinel (mockup 115).';

    public function handle(): int
    {
        $latest = StrategyStageChange::with('version')
            ->whereIn('id', StrategyStageChange::selectRaw('max(id)')->groupBy('strategy_version_id', 'market'))
            ->orderBy('id')->get();

        $on = $latest->filter(fn ($c) => $c->stage->value !== 'paused')->values();
        $runs = StrategyTestRun::query()->where('status', TestRunStatus::Done)->whereIn('strategy_version_id', $on->pluck('strategy_version_id'))
            ->selectRaw('max(id) as id, strategy_version_id, market')->groupBy('strategy_version_id', 'market')->toBase()->get()
            ->keyBy(fn ($r) => $r->strategy_version_id.'|'.$r->market);

        $this->line(json_encode($on->map(fn ($c) => [
            'version_id' => $c->strategy_version_id,
            'version_number' => $c->version?->version_number,
            'run_id' => ($run = $runs[$c->strategy_version_id.'|'.$c->market] ?? null) ? (int) $run->id : null,  // its newest backtest, for Sentinel's Strategies page
            'ir_key' => $c->version?->ir['key'] ?? null,
            'ir_hash' => $c->version?->ir_hash,
            'ir_file' => DecideRuleDraft::exportDir().'/'.($c->version?->ir['key'] ?? '').'.v'.$c->strategy_version_id.'.json',
            'market' => $c->market,
            'stage' => $c->stage->value,
            'since' => $c->created_at?->toIso8601String(),
        ])->all(), JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
