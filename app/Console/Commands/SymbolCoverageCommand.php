<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Enums\CoverageStatus;
use App\Domain\MarketData\Identity\Services\SymbolCoverageReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * "Does every configured symbol resolve to a canonical bar history?"
 *
 * The gate for anything built on Structure or Replay: both read canonical bars through a symbol,
 * and a symbol that resolves to an empty instrument produces not an error but an empty analysis,
 * which reads exactly like a quiet market.
 *
 * Exits non-zero when any symbol is unresolved, so it can gate a deploy or a soak.
 */
class SymbolCoverageCommand extends Command
{
    protected $signature = 'market:symbol-coverage
        {--symbols= : Comma-separated symbols; default is the configured capture watch set}
        {--as-of= : Resolve front-month as of this instant (Y-m-d or Y-m-d H:i); default now (UTC)}
        {--strict : Exit non-zero if ANY symbol is unresolved (default: only on identity failures)}';

    protected $description = 'Report canonical m1 bar coverage per configured symbol (identity + data).';

    public function handle(SymbolCoverageReport $report): int
    {
        $only = $this->option('symbols');
        $symbols = $only ? array_map('trim', explode(',', $only)) : null;

        // The as-of default lives HERE, at the edge, not in the resolver. A resolver that defaulted
        // its own as-of would be reading a clock, and would then be right in production and
        // silently wrong in every replay.
        $asOf = $this->option('as-of')
            ? CarbonImmutable::parse((string) $this->option('as-of'), 'UTC')
            : CarbonImmutable::now('UTC');

        $this->line('  resolving front-month as of '.$asOf->format('Y-m-d H:i:s').' UTC');

        $rows = $report->forSymbols($symbols, $asOf);

        if ($rows === []) {
            $this->warn('No symbols configured — nothing to report.');

            return self::SUCCESS;
        }

        $this->table(
            ['Symbol', 'Basis', 'Canonical instrument', 'Kind', 'Segment', 'M1 rows', 'Earliest', 'Latest', 'Dupes', 'Status', 'Note'],
            array_map(fn ($r) => array_values($r->toRow()), $rows),
        );

        $by = [];
        foreach (CoverageStatus::cases() as $case) {
            $by[$case->value] = count(array_filter($rows, fn ($r) => $r->status === $case));
        }

        $this->newLine();
        $this->line(sprintf(
            '  resolved: %d   no bars: %d   bars on other instrument: %d   identity missing: %d',
            $by['resolved'], $by['no_bars'], $by['bars_on_other_instrument'], $by['identity_missing'],
        ));

        $dupes = array_sum(array_map(fn ($r) => $r->duplicates, $rows));
        $this->line('  duplicate m1 bars: '.$dupes.($dupes === 0 ? '  (primary key makes these structurally impossible)' : '  ← INVESTIGATE'));

        // Identity failures are always a defect: nothing can be collected for a symbol that does not
        // resolve. Missing DATA is a different matter — a newly onboarded market legitimately has
        // none — so it fails the run only under --strict.
        $identityBroken = $by['identity_missing'] + $by['bars_on_other_instrument'];
        $unresolved = $identityBroken + $by['no_bars'];

        if ($identityBroken > 0) {
            $this->newLine();
            $this->error($identityBroken.' symbol(s) do not resolve to the instrument holding their history.');

            return self::FAILURE;
        }

        if ($this->option('strict') && $unresolved > 0) {
            $this->newLine();
            $this->error($unresolved.' symbol(s) have no canonical m1 history.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All configured symbols resolve to a canonical instrument.');

        return self::SUCCESS;
    }
}
