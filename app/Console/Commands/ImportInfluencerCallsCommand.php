<?php

namespace App\Console\Commands;

use App\Domain\Validation\Imports\CallCsvImporter;
use Illuminate\Console\Command;

/**
 * Bulk-imports influencer calls from a CSV into the Mode B pipeline (Validation context).
 * Auto-creates missing influencers, skips duplicates, validates required fields, supports
 * --dry-run, and prints an import summary. No scoring changes.
 */
class ImportInfluencerCallsCommand extends Command
{
    protected $signature = 'influencer:import-calls
        {file : Path to the CSV file}
        {--dry-run : Validate and report without writing anything}';

    protected $description = 'Import influencer calls from a CSV (Validation context).';

    public function handle(CallCsvImporter $importer): int
    {
        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        [$rows, $missing] = $this->readCsv($path);
        if ($missing !== []) {
            $this->error('CSV is missing required column(s): '.implode(', ', $missing));

            return self::FAILURE;
        }

        $report = $importer->import($rows, (bool) $this->option('dry-run'));

        if ($report->dryRun) {
            $this->warn('DRY RUN — nothing was written.');
        }
        $this->info("Imported: {$report->imported}");
        $this->info("Skipped duplicates: {$report->skippedDuplicates}");
        $this->info("Invalid rows: {$report->invalidCount()}");
        if (! $report->dryRun) {
            $this->line("Influencers created: {$report->createdInfluencers}");
        }

        if ($report->invalid !== []) {
            $this->newLine();
            $this->table(['Row', 'Reason'], array_map(fn ($i) => [$i['row'], $i['reason']], $report->invalid));
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: array<int, array<string, string|null>>, 1: string[]}  [rows, missingRequiredColumns]
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);

            return [[], CallCsvImporter::REQUIRED];
        }

        // Normalise header: lowercase, trim, strip a UTF-8 BOM from the first cell.
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $missing = array_values(array_diff(CallCsvImporter::REQUIRED, $header));

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || $line === []) {
                continue; // skip blank lines
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        return [$rows, $missing];
    }
}
