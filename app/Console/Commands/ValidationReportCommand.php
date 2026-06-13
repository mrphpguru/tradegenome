<?php

namespace App\Console\Commands;

use App\Domain\Validation\DTOs\ValidationReport;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Services\ValidationReportBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Validation reporting layer. Generates a Mode-B validation report for an influencer from
 * existing V2–V4 components — the first real demonstration that TradeGenome can answer
 * "does this influencer appear to have an edge?" with regime-conditioned, sample-honest
 * evidence. Read-only; persists nothing.
 */
class ValidationReportCommand extends Command
{
    protected $signature = 'validation:report
        {influencer : Influencer handle}
        {--from= : Window start Y-m-d (default 6 months ago)}
        {--to= : Window end Y-m-d (default today)}
        {--horizon=5 : Scoring horizon in days}
        {--granularity=d1 : Candle granularity (m1|m5|m15|h1|d1)}';

    protected $description = 'Generate a Mode-B validation report for an influencer (Validation context).';

    public function handle(ValidationReportBuilder $builder): int
    {
        $influencer = Influencer::where('handle', $this->argument('influencer'))->first();
        if ($influencer === null) {
            $this->error("Influencer [{$this->argument('influencer')}] not found.");

            return self::FAILURE;
        }

        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::now();
        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : $to->subMonths(6);

        $report = $builder->build($influencer, $from, $to, (int) $this->option('horizon'));

        $this->render($report);

        return self::SUCCESS;
    }

    private function render(ValidationReport $report): void
    {
        $o = $report->score->overall;
        $pct = fn (?float $v) => $v === null ? '—' : $v.'%';
        $num = fn (?float $v) => $v === null ? '—' : (string) $v;
        $basisSym = $o->basis->symbol();

        $this->newLine();
        $this->line("=== Validation Report · <options=bold>{$report->influencer}</> ===");
        $this->line("Window {$report->from->toDateString()} → {$report->to->toDateString()} · horizon {$report->horizonDays}d · basis {$o->basis->label()}");
        $this->line("Calls: {$report->totalCalls}  (scored {$report->scoredCalls}, pending {$report->pendingCalls})");
        $this->newLine();

        $this->line('<options=bold>Overall</>');
        $this->line("  Win rate      {$pct($o->winRate)}");
        $this->line("  Profit factor {$num($o->profitFactor)}");
        $this->line("  Expectancy    {$num($o->expectancy)}{$basisSym}");
        $this->line("  Avg win/loss  {$num($o->avgWin)}{$basisSym} / {$num($o->avgLoss)}{$basisSym}");
        $this->line("  Max drawdown  {$num($o->maxDrawdown)}{$basisSym}");
        $this->line("  Confidence    {$o->confidence->label()}  (sample {$o->sample})");
        $this->newLine();

        if ($report->score->byRegime !== []) {
            $rows = [];
            foreach ($report->score->byRegime as $r) {
                $rows[] = [$r->regime->label(), $r->metrics->sample, $pct($r->metrics->winRate), $num($r->metrics->profitFactor), $r->metrics->confidence->label()];
            }
            $this->table(['Regime', 'n', 'Win rate', 'Profit factor', 'Confidence'], $rows);
        } else {
            $this->warn('No regime breakdown — no scored calls in window.');
        }

        $this->newLine();
        $this->line('<options=bold>Read</> (descriptive — evidence, not advice):');
        $this->line('  '.$this->read($report));
    }

    /** A neutral, mechanical summary line derived from the existing metrics — no new logic. */
    private function read(ValidationReport $report): string
    {
        $o = $report->score->overall;
        if ($o->sample === 0) {
            return 'Not enough scored calls in this window to assess.';
        }

        return sprintf(
            '%d scored calls · win rate %s · profit factor %s · %s confidence. Regime split shown above.',
            $o->sample,
            $o->winRate === null ? '—' : $o->winRate.'%',
            $o->profitFactor === null ? '—' : (string) $o->profitFactor,
            strtolower($o->confidence->label()),
        );
    }
}
