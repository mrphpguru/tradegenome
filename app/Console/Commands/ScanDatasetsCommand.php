<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Services\DatasetDiscovery;
use App\Domain\Dataset\Services\DatasetRegistrar;
use Illuminate\Console\Command;

/**
 * Dataset Explorer — Phase 2. Rebuilds the catalog (`datasets` registry) from existing
 * market-data storage: discovers every dataset inferable from the option-chain
 * warehouse and re-registers its coverage/health. Idempotent — re-runnable any time.
 * The catalog is a derived artifact; this command is its only legitimate writer path.
 */
class ScanDatasetsCommand extends Command
{
    protected $signature = 'dataset:scan';

    protected $description = 'Rebuild the dataset catalog from existing market-data storage (Dataset Explorer).';

    public function handle(DatasetDiscovery $discovery, DatasetRegistrar $registrar): int
    {
        $rows = [];
        foreach ($discovery->discover() as $id) {
            $descriptor = $registrar->register($id);
            $rows[] = [
                $descriptor->id->kind->value,
                $descriptor->id->instrument,
                $descriptor->id->source->value,
                $descriptor->coverage->actualPoints,
                number_format($descriptor->coverage->completeness, 2).'%',
                $descriptor->health->value,
            ];
        }

        if ($rows === []) {
            $this->warn('No datasets discovered — is the option-chain warehouse empty?');

            return self::SUCCESS;
        }

        $this->table(['Kind', 'Instrument', 'Source', 'Points', 'Completeness', 'Health'], $rows);
        $this->info(sprintf('Registered %d datasets.', count($rows)));

        return self::SUCCESS;
    }
}
