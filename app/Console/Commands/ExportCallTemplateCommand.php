<?php

namespace App\Console\Commands;

use App\Domain\Validation\Imports\CallCsvImporter;
use Illuminate\Console\Command;

/**
 * Writes a sample CSV template for influencer:import-calls (Validation context) — the
 * required + optional columns with two example rows (incl. video_title/video_url).
 */
class ExportCallTemplateCommand extends Command
{
    protected $signature = 'influencer:export-template {--path=influencer-calls-template.csv : Where to write the template}';

    protected $description = 'Write a sample influencer-calls CSV template (Validation context).';

    public function handle(): int
    {
        $path = $this->option('path');
        $columns = [...CallCsvImporter::REQUIRED, ...CallCsvImporter::OPTIONAL];

        $handle = fopen($path, 'w');
        fputcsv($handle, $columns);
        fputcsv($handle, [
            'abctrader', 'NIFTY', 'bull', '2026-06-10 09:30', '5m', 'https://youtu.be/abc?t=120',
            '24800', '25000', '24700', 'trade', 'high conviction', 'Nifty Setup June 10', 'https://youtube.com/watch?v=abc',
        ]);
        fputcsv($handle, [
            'abctrader', 'CRUDEOIL', 'bear', '2026-06-11 14:00', '15m', 'https://youtu.be/def',
            '', '', '', 'watch', '', 'Crude view', 'https://youtube.com/watch?v=def',
        ]);
        fclose($handle);

        $this->info("Template written to {$path}");
        $this->line('Columns: '.implode(', ', $columns));

        return self::SUCCESS;
    }
}
