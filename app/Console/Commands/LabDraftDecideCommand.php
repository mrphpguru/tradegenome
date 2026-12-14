<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The owner's decision on a rule draft from Telegram (SB-3): Sentinel's ✅ / ❌ buttons call this; Sentinel never
 * writes Laravel tables. Approve stores the rule as a strategy version and writes it for the nightly test.
 */
class LabDraftDecideCommand extends Command
{
    protected $signature = 'lab:draft-decide {id : draft id} {decision : approve|reject|needs-person|reopen} {--note= : why}';

    protected $description = 'Approve or decline an AI rule draft (SB-3).';

    public function handle(DecideRuleDraft $decide): int
    {
        $draft = LabRuleDraft::find((int) $this->argument('id'));
        if (! $draft) {
            $this->line(json_encode(['error' => 'no such draft']));

            return self::FAILURE;
        }
        try {
            $note = $this->option('note');
            $out = match ($this->argument('decision')) {
                'approve' => ['version_id' => $decide->approve($draft, null, $note)->id],
                'reject' => $decide->decline($draft, LabDraftStatus::Rejected, null, $note) ?? [],
                'needs-person' => $decide->decline($draft, LabDraftStatus::NeedsPerson, null, $note) ?? [],
                'reopen' => $decide->reopen($draft) ?? [],
                default => throw new InvalidArgumentException('decision must be approve, reject, needs-person or reopen'),
            };
        } catch (InvalidArgumentException $e) {
            $this->line(json_encode(['draft_id' => $draft->id, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
        $draft->refresh();
        $this->line(json_encode(['draft_id' => $draft->id, 'status' => $draft->status->value] + $out));

        return self::SUCCESS;
    }
}
