<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraftDeletion;
use App\Domain\PublicLab\Support\RuleDraftList;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Archive, restore or delete any rule draft (mockup 124, owner 26 Dec 2026).
 *
 * Archive keeps everything and stops paper trading; the rule's export moves aside, so Sentinel no longer lists it.
 * Delete removes the rule, its tests and its paper record and leaves one line (LabRuleDraftDeletion). Real trades are
 * never touched: strategy_executions and execution_groups CASCADE on strategy_versions, so a version that any journal
 * table points at stays as the trades' record. A version another draft also uses keeps its tests and paper.
 */
final class RetireRuleDraft
{
    /** Tables that hold the owner's own trading record and point at a version. */
    private const JOURNAL = ['strategy_executions', 'execution_groups', 'execution_reviews', 'behavioral_signals', 'trade_plans'];

    public function __construct(private readonly ChangeStrategyStage $stage) {}

    /**
     * What archive or delete would do to this draft, for the question on screen.
     *
     * @return array{name: string, tested: bool, on_paper: bool, paper_trades: int, real_trades: int, shared: bool, archived: bool}
     */
    public function preview(LabRuleDraft $draft): array
    {
        $version = $draft->version;

        return [
            'name' => self::name($draft),
            'tested' => $version && StrategyTestRun::where('strategy_version_id', $version->id)->exists(),
            'on_paper' => $version && ! $this->usedByOthers($draft, activeOnly: true) && $this->paperMarkets($version)->isNotEmpty(),
            'paper_trades' => $version ? $this->paperTrades($version) : 0,
            'real_trades' => $version ? DB::table('strategy_executions')->where('strategy_version_id', $version->id)->count() : 0,
            'shared' => $version && $this->usedByOthers($draft),
            'archived' => $draft->archived_at !== null,
        ];
    }

    public function archive(LabRuleDraft $draft, ?User $by = null): void
    {
        if ($draft->archived_at !== null) {
            return;
        }
        DB::transaction(function () use ($draft, $by) {
            $draft->update(['archived_at' => now()]);
            if (($version = $draft->version) && ! $this->usedByOthers($draft, activeOnly: true)) {
                foreach ($this->paperMarkets($version) as $market) {
                    ($this->stage)($version, $market, StrategyStage::Paused, $by, 'Archived');
                }
                $this->syncStrategy($version->strategy);
            }
        });
        if (($version = $draft->version) && ! $this->usedByOthers($draft, activeOnly: true)) {
            self::move(DecideRuleDraft::exportFile($version), DecideRuleDraft::exportFile($version, archived: true));
        }
    }

    /** Back in the list as it was; paper trading stays stopped until the owner starts it again. */
    public function restore(LabRuleDraft $draft): void
    {
        if ($draft->archived_at === null) {
            return;
        }
        DB::transaction(function () use ($draft) {
            $draft->update(['archived_at' => null]);
            if ($draft->version) {
                $this->syncStrategy($draft->version->strategy);
            }
        });
        if ($version = $draft->version) {
            self::move(DecideRuleDraft::exportFile($version, archived: true), DecideRuleDraft::exportFile($version));
        }
    }

    public function delete(LabRuleDraft $draft, ?User $by = null): void
    {
        $files = DB::transaction(function () use ($draft, $by) {
            $version = $draft->version;
            $last = $version ? StrategyTestRun::with('version')->where('strategy_version_id', $version->id)->where('kind', StrategyTestRun::OFFICIAL)
                ->where('status', TestRunStatus::Done->value)->latest('id')->first() : null;
            $about = $this->preview($draft);
            $kept = $version && ($about['shared'] || $this->inJournal($version));
            LabRuleDraftDeletion::create([
                'draft_id' => $draft->id, 'name' => mb_substr($about['name'], 0, 200), 'market' => $draft->ir['market'] ?? null,
                'source_url' => $draft->source_url, 'file_hash' => $draft->file_hash, 'ir_hash' => $version?->ir_hash,
                'result' => $last ? RuleDraftList::result($last, $draft->ir) + ['verdict' => $last->result['verdict'] ?? null] : null,
                'paper_trades' => $about['paper_trades'], 'real_trades' => $about['real_trades'],
                'strategy_version_id' => $kept && ! $about['shared'] ? $version->id : null, 'deleted_by' => $by?->id,
            ]);
            if (! $version || $about['shared']) {
                $this->archive($draft, $by);  // the rule stays for the other draft; if that one is archived, so is the strategy
                $draft->delete();

                return [];
            }
            $draft->delete();
            $files = [...$this->files($version), ...StrategySearch::where('strategy_version_id', $version->id)->get()->flatMap->files()->all()];
            StrategyTestRun::withChanges()->where('strategy_version_id', $version->id)->delete();
            StrategyStageChange::where('strategy_version_id', $version->id)->delete();
            StrategySearch::where('strategy_version_id', $version->id)->delete();
            $strategy = $version->strategy;
            if ($kept) {
                $version->update(['is_active' => false]);
            } else {
                $version->delete();
            }
            $this->syncStrategy($strategy);

            return $files;
        });
        File::delete($files);
    }

    public static function name(LabRuleDraft $draft): string
    {
        return trim((string) ($draft->ir['name'] ?? '')) ?: 'Untitled';
    }

    /** @return list<string> every file Sentinel or Laravel wrote for this version's rule, tests and paper record */
    private function files(StrategyVersion $version): array
    {
        $files = [DecideRuleDraft::exportFile($version), DecideRuleDraft::exportFile($version, archived: true),
            ...File::glob(PaperRecord::dir().'/v'.$version->id.'__*.json'), ...File::glob(PaperRecord::secondsDir().'/v'.$version->id.'__*.json'),
            ...File::glob(storage_path('bot-sentinel/leg-seconds/v'.$version->id.'_*.jsonl'))];
        foreach (StrategyTestRun::withChanges()->where('strategy_version_id', $version->id)->pluck('id') as $run) {
            array_push($files, TestRunTrades::file($run), QueueChangeChecks::file($run));
        }
        // the bench names its file by the rule's key, which versions and hand-coded strategies share: only this rule's own
        if (! StrategyVersion::where('ir_hash', $version->ir_hash)->whereKeyNot($version->id)->exists()) {
            foreach (File::glob(storage_path('bot-sentinel/public-bench/'.($version->ir['key'] ?? '-').'__*.json')) as $f) {
                if ((json_decode((string) File::get($f), true)['ir_hash'] ?? null) === $version->ir_hash) {
                    $files[] = $f;
                }
            }
        }

        return $files;
    }

    private static function move(string $from, string $to): void
    {
        if (is_file($from)) {
            File::ensureDirectoryExists(dirname($to));
            File::move($from, $to);
        }
    }

    /** @return Collection<int, string> */
    private function paperMarkets(StrategyVersion $version): Collection
    {
        return StrategyStageChange::where('strategy_version_id', $version->id)->orderBy('id')->get()->groupBy('market')
            ->filter(fn ($changes) => $changes->last()->stage === StrategyStage::Paper)->keys();
    }

    private function paperTrades(StrategyVersion $version): int
    {
        return StrategyStageChange::where('strategy_version_id', $version->id)->distinct()->pluck('market')
            ->sum(fn ($m) => (int) (PaperRecord::read($version->id, $m)['summary']['trades'] ?? 0));
    }

    private function usedByOthers(LabRuleDraft $draft, bool $activeOnly = false): bool
    {
        return LabRuleDraft::where('strategy_version_id', $draft->strategy_version_id)->whereKeyNot($draft->id)
            ->when($activeOnly, fn ($q) => $q->whereNull('archived_at'))->exists();
    }

    private function inJournal(StrategyVersion $version): bool
    {
        return collect(self::JOURNAL)->contains(fn ($t) => DB::table($t)->where('strategy_version_id', $version->id)->exists());
    }

    /**
     * The strategy record follows its drafts: offered for new trades while one is in the list, archived when none is,
     * gone when nothing is left. One with a version the owner made by hand is left alone.
     */
    private function syncStrategy(Strategy $strategy): void
    {
        $versions = $strategy->versions()->pluck('id');
        if ($versions->isEmpty()) {
            $strategy->delete();

            return;
        }
        $drafts = LabRuleDraft::whereIn('strategy_version_id', $versions)->get(['strategy_version_id', 'archived_at']);
        $known = $drafts->pluck('strategy_version_id')->merge(LabRuleDraftDeletion::whereIn('strategy_version_id', $versions)->pluck('strategy_version_id'));
        if ($drafts->contains(fn ($d) => $d->archived_at === null)) {
            $strategy->update(['archived_at' => null]);
        } elseif ($versions->diff($known)->isEmpty()) {
            $strategy->update(['archived_at' => $strategy->archived_at ?? now()]);
        }
    }
}
