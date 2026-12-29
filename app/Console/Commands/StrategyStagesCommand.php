<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use Illuminate\Console\Command;

/**
 * Sentinel's read of the owner's stage decisions (mockup 115, phase 2): JSON list of every rule version and market whose
 * current stage is not paused, with the rule's export file. Sentinel's runner trades the "paper" ones on paper.
 */
class StrategyStagesCommand extends Command
{
    protected $signature = 'strategy:stages {--tested : the versions with a finished official test instead, for the Strategies page of a market}';

    protected $description = 'Current stage of every block-rule version per market, for Sentinel (mockup 115).';

    public function handle(): int
    {
        if ($this->option('tested')) {
            $this->line(json_encode($this->tested(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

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
            'words' => (object) app(IrRenderer::class)->startWords($c->version?->ir ?? []),  // for its trades' Story (alerts/stories.py)
        ])->all(), JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /** Every approved version that is not archived, newest first, with the headline of its newest official test: ₹ for option legs, R for chart rules. */
    private function tested(): array
    {
        $drafts = LabRuleDraft::with('version')->where('status', LabDraftStatus::Approved)->whereNull('archived_at')->whereNotNull('strategy_version_id')
            ->latest('id')->get()->filter(fn ($d) => $d->version !== null)->unique(fn ($d) => $d->strategy_version_id.'|'.($d->ir['market'] ?? ''));
        $runs = StrategyTestRun::query()->where('status', TestRunStatus::Done)->where('kind', StrategyTestRun::OFFICIAL)
            ->whereIn('strategy_version_id', $drafts->pluck('strategy_version_id'))->orderBy('id')
            ->get(['id', 'strategy_version_id', 'market', 'result->money as money', 'result->trades as trades', 'result->net_r as net_r'])
            ->keyBy(fn ($r) => $r->strategy_version_id.'|'.$r->market);

        return $drafts->map(function ($d) use ($runs) {
            $run = $runs[$d->strategy_version_id.'|'.($d->ir['market'] ?? '')] ?? null;
            if (! $run) {
                return null;
            }
            $m = is_string($run->money) ? json_decode($run->money, true) : null;

            return ['version_id' => $d->strategy_version_id, 'version_number' => $d->version->version_number, 'name' => $d->ir['name'] ?? $d->summary, 'market' => $d->ir['market'],
                'unit' => $m ? 'inr' : 'r', 'trades' => (int) ($m['trades'] ?? $run->trades), 'net' => (float) ($m['net_inr'] ?? $run->net_r),
                'fall' => isset($m['worst_drawdown_inr']) ? abs((float) $m['worst_drawdown_inr']) : null, 'path' => '/admin/system/lab-requests?draft='.$d->id];
        })->filter()->values()->all();
    }
}
