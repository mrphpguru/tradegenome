<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Models\LabRuleDraft;
use Illuminate\Console\Command;

/**
 * The strategy factory's door for Sentinel (SB-4 P3): `readings <id>` prints a draft's reading set (JSON) for the
 * factory to test; `verdict <id> <file>` stores the factory's verdict on the draft. Sentinel never writes Laravel tables.
 */
class LabFactoryCommand extends Command
{
    protected $signature = 'lab:factory {action : readings|verdict|check} {id : draft id, or 0 for check} {file? : verdict JSON file, or the ir to check}';

    protected $description = 'Strategy factory: a draft\'s reading set out, its verdict in (SB-4 P3).';

    public function handle(): int
    {
        if ($this->argument('action') === 'check') {  // an ir before import: mended (add / move fixes), then its errors
            $ir = json_decode((string) @file_get_contents((string) $this->argument('file')), true);
            if (! is_array($ir)) {
                $this->line(json_encode(['error' => 'no ir file']));

                return self::FAILURE;
            }
            $r = app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($ir, [])[0];
            $this->line(json_encode(['ir' => $r['ir'], 'errors' => $r['errors']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $d = LabRuleDraft::find((int) $this->argument('id'));
        if ($d === null) {
            $this->line(json_encode(['error' => 'no such draft']));

            return self::FAILURE;
        }
        if ($this->argument('action') === 'readings') {
            $this->line(json_encode(['draft_id' => $d->id, 'family' => $d->family, 'source_url' => $d->source_url, 'examples' => $d->examples ?? [],
                // a draft from before the factory: its saved rule + the standard variations (its choices' paths may be stale)
                'readings' => $d->readings ?? app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($d->ir ?? [], [], [], 'The saved rule')],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $file = (string) $this->argument('file');
        $v = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($v)) {
            $this->line(json_encode(['error' => 'no verdict file']));

            return self::FAILURE;
        }
        $d->update(['verdict' => $v]);
        $this->line(json_encode(['draft_id' => $d->id, 'stored' => true]));

        return self::SUCCESS;
    }
}
