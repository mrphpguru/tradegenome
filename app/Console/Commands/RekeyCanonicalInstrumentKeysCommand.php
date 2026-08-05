<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Services\CanonicalKeyRekeyService;
use Illuminate\Console\Command;

/**
 * I-1/I-2 — re-key instruments.canonical_key to CanonicalKeyBuilder grammar.
 * Default is dry-run. --execute performs UPDATE … WHERE id=… (ids never change).
 */
class RekeyCanonicalInstrumentKeysCommand extends Command
{
    protected $signature = 'market:rekey-canonical-keys
        {--execute : Apply UPDATEs (default is dry-run only)}
        {--json : Print manifest as JSON}';

    protected $description = 'I-1/I-2: dry-run or apply canonical_key normalization (instrument_id unchanged).';

    public function handle(CanonicalKeyRekeyService $rekey): int
    {
        $execute = (bool) $this->option('execute');
        $manifest = $rekey->manifest();
        $gate = $rekey->validate($manifest);

        if ($this->option('json')) {
            $this->line(json_encode([
                'dry_run' => ! $execute,
                'validation' => $gate,
                'manifest' => $manifest,
            ], JSON_PRETTY_PRINT));
        } else {
            $this->table(
                ['id', 'old_canonical_key', 'proposed_canonical_key', 'kind', 'product_id', 'active', 'changed'],
                array_map(fn (array $r) => [
                    $r['instrument_id'],
                    $r['old_canonical_key'],
                    $r['proposed_canonical_key'],
                    $r['kind'],
                    $r['product_id'] ?? 'NULL',
                    $r['active'] ? '1' : '0',
                    $r['changed'] ? 'yes' : 'no',
                ], $manifest),
            );
        }

        if (! $gate['ok']) {
            foreach ($gate['errors'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $result = $rekey->apply($manifest, dryRun: ! $execute);
        $mode = $execute ? 'EXECUTED' : 'DRY-RUN';
        $this->info("{$mode}: would_update/updated={$result['updated']} unchanged={$result['unchanged']} total=".count($manifest));

        if (! $execute) {
            $this->warn('No writes. Re-run with --execute to apply (after explicit GO).');
        }

        return self::SUCCESS;
    }
}
