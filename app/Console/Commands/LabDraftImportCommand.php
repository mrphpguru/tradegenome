<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\ImportRuleDraft;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Reads AI rule drafts (contracts/rule_draft.schema.json) that Sentinel's Gemini step wrote, checks them against the
 * rule blocks and stores them for the owner's decision (SB-3). Prints one JSON line per file for Sentinel's Telegram note.
 */
class LabDraftImportCommand extends Command
{
    protected $signature = 'lab:draft-import {files* : draft JSON files}';

    protected $description = 'Import AI rule drafts for the owner to approve (SB-3).';

    public function handle(ImportRuleDraft $import): int
    {
        $failed = false;
        foreach ($this->argument('files') as $file) {
            if (! is_file($file)) {
                $this->line(json_encode(['file' => $file, 'error' => 'no such file']));
                $failed = true;

                continue;
            }
            try {
                $d = $import((string) file_get_contents($file));
                $this->line(json_encode(['file' => $file, 'draft_id' => $d->id, 'request_id' => $d->request_id,
                    'status' => $d->status->value, 'errors' => $d->errors, 'not_fitting' => $d->not_fitting], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } catch (InvalidArgumentException $e) {
                $this->line(json_encode(['file' => $file, 'error' => $e->getMessage()]));
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
