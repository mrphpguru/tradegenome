<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Analysis\DetectorComparison;
use Illuminate\Console\Command;

/**
 * Detector version comparison (docs/smc-engine-clasic/27 Priority 4). Diffs two params versions of a
 * fact type and — against the reviewed dataset — reports whether the change improved detection.
 *
 * Workflow: build v1 → review facts → bump params_version + tune params → build v2 → compare.
 *   php artisan structure:compare NIFTY m5 imbalance.fvg --a=1 --b=2
 */
class StructureCompareCommand extends Command
{
    protected $signature = 'structure:compare {symbol} {timeframe} {factType} {--a=} {--b=}';

    protected $description = 'Compare two detector params versions for a fact type (added/removed/changed + accuracy).';

    public function handle(DetectorComparison $cmp): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $tf = $this->argument('timeframe');
        $type = $this->argument('factType');

        $versions = $cmp->versions($symbol, $tf, $type);
        if (count($versions) < 2 && (! $this->option('a') || ! $this->option('b'))) {
            $this->warn('Need two params versions. Present: ['.implode(', ', $versions).'].');
            $this->line('Backfill a second version: bump config structure.detectors.*.params_version, then structure:build again.');

            return self::SUCCESS;
        }

        $a = $this->option('a') ?: $versions[0];
        $b = $this->option('b') ?: $versions[1];
        $r = $cmp->compare($symbol, $tf, $type, $a, $b);

        $this->info("Comparing {$type} on {$symbol} {$tf}:  v{$a} ({$r['a']['count']}) → v{$b} ({$r['b']['count']})");
        $this->table(['Δ', 'Count'], [
            ['<fg=green>Added</>', $r['added']],
            ['<fg=red>Removed</>', $r['removed']],
            ['Changed', $r['changed']],
            ['Kept', $r['kept']],
        ]);

        $acc = $r['accuracy'];
        if ($acc['reviewed'] === 0) {
            $this->line('No reviewed facts yet — review some in the Validation Lab to get an accuracy delta.');
        } else {
            $arrow = $acc['delta'] > 0 ? '<fg=green>▲</>' : ($acc['delta'] < 0 ? '<fg=red>▼</>' : '=');
            $this->line("Accuracy vs {$acc['reviewed']} reviewed:  v{$a} {$acc['a']}%  →  v{$b} {$acc['b']}%   {$arrow} {$acc['delta']}");
            $this->line("  good drops (removed incorrect): <fg=green>{$acc['good_drops']}</>   bad drops (removed correct): <fg=red>{$acc['bad_drops']}</>   still-wrong kept: {$acc['bad_keeps']}");
        }

        return self::SUCCESS;
    }
}
