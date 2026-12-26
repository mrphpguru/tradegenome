<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Actions\PublishVersionAction;
use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\StrategyCompiler\Blocks\IrHasher;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * The owner's decision on a rule draft (SB-3): approve = the rule becomes a strategy version (blocks stored, never
 * changed) and is written for Sentinel's nightly test; or not testable / needs a person. Also changes one setting
 * of an undecided draft (picking a choice or editing a block), re-checked against the blocks.
 */
final class DecideRuleDraft
{
    public function __construct(
        private readonly IrValidator $validator,
        private readonly IrRenderer $renderer,
        private readonly IrHasher $hasher,
        private readonly PublishVersionAction $publish,
    ) {
    }

    public static function exportDir(): string
    {
        return storage_path('bot-sentinel/strategy-ir');
    }

    /** A version's export; an archived rule's sits in archived/, which Sentinel's list does not read (mockup 124). */
    public static function exportFile(StrategyVersion $version, bool $archived = false): string
    {
        return self::exportDir().($archived ? '/archived' : '').'/'.($version->ir['key'] ?? '').'.v'.$version->id.'.json';
    }

    /** Where a version's export is now: a test queued before its rule was archived still finds it. */
    public static function exportPath(StrategyVersion $version): string
    {
        $archived = self::exportFile($version, archived: true);

        return is_file($archived) ? $archived : self::exportFile($version);
    }

    public function approve(LabRuleDraft $draft, ?User $by = null, ?string $note = null): StrategyVersion
    {
        $this->undecided($draft);
        $errors = $this->validator->validate($draft->ir ?? []);
        if ($errors !== [] || ($draft->not_fitting ?? []) !== []) {
            throw new InvalidArgumentException('This draft does not fit the blocks yet: '.implode('; ', $errors ?: $draft->not_fitting));
        }
        $by ??= User::where('is_super_admin', true)->orderBy('id')->first()
            ?? throw new InvalidArgumentException('No owner account (super admin) to own the strategy.');
        $ir = $draft->ir;
        $hash = $this->hasher->hash($ir);

        $version = DB::transaction(function () use ($draft, $by, $ir, $hash, $note) {
            $strategy = $this->strategyOf($draft, $by) ?? Strategy::firstOrCreate(
                ['user_id' => $by->id, 'name' => mb_substr($ir['name'], 0, 80)],
                ['description' => 'Truth Lab rule '.$ir['key'].(isset($ir['source']['url']) ? ' · '.$ir['source']['url'] : '')],
            );
            if ($strategy->archived_at !== null) {
                $strategy->update(['archived_at' => null]);
            }
            $active = StrategyVersion::where('strategy_id', $strategy->id)->where('is_active', true)->first();
            $version = $active?->ir_hash === $hash ? $active : ($this->publish)(new StrategyVersionData(
                strategyId: $strategy->id,
                entryRules: $this->renderer->text($ir),
                timeframe: $ir['tf'],
                markets: [$ir['market']],
                notes: 'Truth Lab'.($draft->request_id ? ' request #'.$draft->request_id : '').', rule draft #'.$draft->id,
                ir: $ir,
                irHash: $hash,
            ));
            $draft->update(['status' => LabDraftStatus::Approved, 'decided_by' => $by->id, 'decided_at' => now(),
                'note' => $note ?? $draft->note, 'strategy_version_id' => $version->id]);

            return $version;
        });
        $this->export($version, $draft);

        return $version;
    }

    /** A changed rule is the next version of the strategy it came from, whatever its new name; a copy for another market is its own strategy. */
    private function strategyOf(LabRuleDraft $draft, User $by): ?Strategy
    {
        $from = $draft->parent;
        for ($i = 0; $from && ! $from->version && $i < 20; $i++) {
            $from = $from->parent;
        }
        $strategy = ($from->ir['market'] ?? null) === $draft->ir['market'] ? $from?->version?->strategy : null;

        return $strategy?->user_id === $by->id ? $strategy : null;
    }

    public function decline(LabRuleDraft $draft, LabDraftStatus $to, ?User $by = null, ?string $note = null): void
    {
        if (! in_array($to, [LabDraftStatus::Rejected, LabDraftStatus::NeedsPerson], true)) {
            throw new InvalidArgumentException('Use approve() to approve.');
        }
        $this->undecided($draft);
        $draft->update(['status' => $to, 'decided_by' => $by?->id, 'decided_at' => $to === LabDraftStatus::Rejected ? now() : null, 'note' => $note]);
    }

    /** Takes back a "not testable" decision (owner, 14 Dec 2026): the draft is checked again and waits for a decision. */
    public function reopen(LabRuleDraft $draft): void
    {
        if ($draft->status !== LabDraftStatus::Rejected) {
            throw new InvalidArgumentException('Only a draft marked not testable can be reopened.');
        }
        $this->inList($draft);
        $draft->update(['decided_by' => null, 'decided_at' => null, 'note' => null]);
        $this->recheck($draft, $draft->ir ?? []);
    }

    /** Sets one value at a path like "target.params.r" or "setup[1].window.to", then re-checks the whole rule. */
    public function change(LabRuleDraft $draft, string $path, mixed $value): void
    {
        $this->undecided($draft);
        $ir = $draft->ir ?? [];
        $ref = &$ir;
        foreach ($this->segments($path) as $seg) {
            if (! is_array($ref) || (is_int($seg) && ! array_key_exists($seg, $ref))) {
                throw new InvalidArgumentException("No setting at {$path}.");
            }
            $ref = &$ref[$seg];
        }
        $ref = $value;
        unset($ref);
        $this->recheck($draft, $ir);
    }

    /** Replaces the whole rule (the owner's own edit of the blocks). */
    public function replace(LabRuleDraft $draft, array $ir): void
    {
        $this->undecided($draft);
        $this->recheck($draft, $ir);
    }

    private function recheck(LabRuleDraft $draft, array $ir): void
    {
        $errors = $this->validator->validate($ir);
        $draft->update([
            'ir' => $ir,
            'errors' => $errors,
            'status' => ($errors === [] && ($draft->not_fitting ?? []) === []) ? LabDraftStatus::Pending : LabDraftStatus::NeedsPerson,
        ]);
    }

    /** @return list<string|int> */
    private function segments(string $path): array
    {
        if (! preg_match('/^[a-z_]+(\[\d+\])?(\.[a-z_]+(\[\d+\])?)*$/', $path)) {
            throw new InvalidArgumentException("Bad setting path {$path}.");
        }
        preg_match_all('/([a-z_]+)|\[(\d+)\]/', $path, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => isset($x[2]) && $x[2] !== '' ? (int) $x[2] : $x[1], $m);
    }

    private function inList(LabRuleDraft $draft): void
    {
        if ($draft->archived_at !== null) {
            throw new InvalidArgumentException('Draft #'.$draft->id.' is archived. Restore it first.');
        }
    }

    private function undecided(LabRuleDraft $draft): void
    {
        $this->inList($draft);
        if (in_array($draft->status, [LabDraftStatus::Approved, LabDraftStatus::Rejected], true)) {
            throw new InvalidArgumentException('Draft #'.$draft->id.' is already decided ('.$draft->status->label().').');
        }
    }

    private function export(StrategyVersion $version, LabRuleDraft $draft): void
    {
        File::ensureDirectoryExists(self::exportDir());
        $ir = $version->ir;
        $out = [
            'contract' => 'strategy_ir v1 export (SB-3); Laravel writes, Sentinel reads; never edit by hand',
            'version_id' => $version->id,
            'version_number' => $version->version_number,
            'ir_hash' => $version->ir_hash,
            'request_id' => $draft->request_id,
            'draft_id' => $draft->id,
            'approved_at' => now()->toIso8601String(),
            'sheet' => $this->renderer->sheet($ir, $draft->summary, $draft->marks ?? []),
            'ir' => $ir,
        ];
        $path = self::exportFile($version);
        File::put($path.'.tmp', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        File::move($path.'.tmp', $path);
    }
}
