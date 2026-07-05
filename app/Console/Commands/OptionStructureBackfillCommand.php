<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFactEdge;
use App\Domain\MarketData\OptionStructure\Pipeline\CaptureProcessor;
use Illuminate\Console\Command;

/**
 * Production backfill for the Option Structure fact graph (docs/option-structure-engine/12). Runs every
 * historical OptionChainCapture through the ONE canonical pipeline (via CaptureProcessor) — the exact
 * same chain live ingestion uses. Idempotent (content-hash ids), so it is safe to re-run and resume.
 * Operational: per-scope progress, per-capture error isolation, and throughput/volume metrics.
 */
class OptionStructureBackfillCommand extends Command
{
    protected $signature = 'option-structure:backfill
        {--underlying= : limit to one underlying (e.g. NIFTY)}
        {--expiry= : limit to one expiry date (Y-m-d)}
        {--scopes= : max number of (underlying,expiry) scopes to process}
        {--fresh : truncate the option fact store first}';

    protected $description = 'Backfill the option.* fact graph from historical captures through the canonical pipeline';

    public function handle(CaptureProcessor $processor): int
    {
        if ($this->option('fresh') && $this->confirm('Truncate option_structure_facts + edges?', false)) {
            OptionStructureFactEdge::query()->truncate();
            OptionStructureFact::query()->truncate();
            $this->warn('Option fact store truncated.');
        }

        $scopes = $this->scopes();
        if ($scopes->isEmpty()) {
            $this->error('No captures match the given filters.');

            return self::FAILURE;
        }

        $t0 = microtime(true);
        $totals = ['captures' => 0, 'primary' => 0, 'dynamics' => 0, 'archetype' => 0, 'failed' => 0];

        foreach ($scopes as $scope) {
            $this->processScope($processor, $scope->underlying, $scope->expiry_date, $totals);
        }

        $elapsed = microtime(true) - $t0;
        $this->newLine();
        $this->table(['metric', 'value'], [
            ['scopes', $scopes->count()],
            ['captures processed', $totals['captures']],
            ['primary facts', $totals['primary']],
            ['dynamics facts', $totals['dynamics']],
            ['archetype facts', $totals['archetype']],
            ['failed captures', $totals['failed']],
            ['duration', round($elapsed, 1).'s'],
            ['throughput', $totals['captures'] > 0 ? round($totals['captures'] / max($elapsed, 0.001), 1).' captures/s' : '—'],
        ]);

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function scopes()
    {
        return OptionChainCapture::query()
            ->when($this->option('underlying'), fn ($q, $u) => $q->where('underlying', $u))
            ->when($this->option('expiry'), fn ($q, $e) => $q->whereDate('expiry_date', $e))
            ->selectRaw('underlying, expiry_date, count(*) as c')
            ->groupBy('underlying', 'expiry_date')
            ->orderByDesc('c')
            ->when($this->option('scopes'), fn ($q, $n) => $q->limit((int) $n))
            ->get();
    }

    private function processScope(CaptureProcessor $processor, string $underlying, $expiry, array &$totals): void
    {
        $query = OptionChainCapture::query()
            ->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
            ->orderBy('captured_at')->orderBy('id');

        $bar = $this->output->createProgressBar($query->count());
        $bar->setFormat("  {$underlying} {$expiry->format('Y-m-d')} [%bar%] %current%/%max% %message%");
        $bar->setMessage('');
        $bar->start();

        $index = 0;
        foreach ($query->cursor() as $capture) {   // cursor: one capture in memory at a time
            try {
                $r = $processor->process($capture, $index);
                $totals['primary'] += $r['primary'];
                $totals['dynamics'] += $r['dynamics'];
                $totals['archetype'] += $r['archetype'];
            } catch (\Throwable $e) {
                $totals['failed']++;
                $bar->setMessage('last error: '.substr($e->getMessage(), 0, 60));
                report($e);
            }
            $totals['captures']++;
            $index++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
    }
}
