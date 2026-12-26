<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use Illuminate\Support\Str;

/**
 * Saves a rule made or changed in the strategy builder as a rule draft, so it goes through the same Approve → Test
 * now → Paper flow as an AI draft. An undecided draft is updated in place; a decided one (approved or not testable)
 * is never changed, so the builder saves a new draft from it. A person built it, so the AI's "doesn't fit" notes
 * no longer apply; what's left are the block checks.
 */
final class SaveBuiltRule
{
    public const MODEL = 'builder';

    public function __construct(private readonly IrValidator $validator)
    {
    }

    public function __invoke(array $ir, ?LabRuleDraft $from = null): LabRuleDraft
    {
        $errors = $this->validator->validate($ir);
        $status = $errors === [] ? LabDraftStatus::Pending : LabDraftStatus::NeedsPerson;
        $summary = is_string($ir['name'] ?? null) ? $ir['name'] : null;

        if ($from && in_array($from->status, [LabDraftStatus::Pending, LabDraftStatus::NeedsPerson], true)) {
            $left = $from->not_fitting ?? [];
            $from->update(['ir' => $ir, 'errors' => $errors, 'not_fitting' => [], 'status' => $status, 'archived_at' => null,
                'note' => $left === [] ? $from->note : trim(($from->note ? $from->note.' ' : '').'Tested without: '.implode('; ', $left))]);

            return $from;
        }

        return LabRuleDraft::create([
            'request_id' => $from?->request_id,
            'source_url' => $from?->source_url ?? (is_string($ir['source']['url'] ?? null) ? mb_substr($ir['source']['url'], 0, 500) : null),
            'model' => self::MODEL,
            'file_hash' => hash('sha256', 'builder|'.Str::uuid()),
            'summary' => $summary,
            'ir' => $ir,
            'choices' => [],
            'marks' => [],
            'not_fitting' => [],
            'errors' => $errors,
            'status' => $status,
            'note' => $from ? 'Built from draft #'.$from->id : null,
        ]);
    }
}
