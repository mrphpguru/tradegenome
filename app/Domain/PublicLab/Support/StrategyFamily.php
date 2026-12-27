<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\VersionComparison;
use Illuminate\Support\Collection;

/**
 * The versions of one strategy (mockup 128, owner 26 Dec 2026): its approved drafts on one market that are not archived,
 * oldest version first. A draft waiting for a decision, or a copy for another market, is not a version of it.
 */
final class StrategyFamily
{
    /** @return Collection<int, LabRuleDraft> one draft per version, with its version */
    public static function of(LabRuleDraft $draft): Collection
    {
        if ($draft->status !== LabDraftStatus::Approved || $draft->archived_at !== null || ! $draft->version) {
            return collect();
        }

        return LabRuleDraft::with('version')->where('status', LabDraftStatus::Approved)->whereNull('archived_at')
            ->whereHas('version', fn ($q) => $q->where('strategy_id', $draft->version->strategy_id))->latest('id')->get()
            ->where('ir.market', $draft->ir['market'] ?? null)->unique('strategy_version_id')
            ->sortBy('version.version_number')->values();
    }

    /** The version a version was changed from: the one it was opened from in the builder, else the one before it. */
    public static function base(LabRuleDraft $draft, Collection $family): ?LabRuleDraft
    {
        $before = $family->filter(fn ($d) => $d->version->version_number < $draft->version->version_number);
        $from = $draft->parent;

        return ($from ? $before->firstWhere('strategy_version_id', $from->strategy_version_id) : null) ?? $before->last();
    }

    /**
     * Each version's official run on the strategy's own market: the finished one, else the one that waits or failed.
     *
     * @return Collection<int, StrategyTestRun> by strategy_version_id, without results
     */
    public static function runs(Collection $family): Collection
    {
        return StrategyTestRun::whereIn('strategy_version_id', $family->pluck('strategy_version_id'))->where('kind', StrategyTestRun::OFFICIAL)
            ->where('market', $family->first()?->ir['market'] ?? '')->latest('id')
            ->get(['id', 'strategy_version_id', 'market', 'kind', 'status', 'updated_at'])->groupBy('strategy_version_id')
            ->map(fn ($r) => $r->firstWhere('status', TestRunStatus::Done) ?? $r->first());
    }

    /** The tested versions side by side on the days they share; null when fewer than two can be compared. */
    public static function compare(Collection $family, Collection $runs): ?array
    {
        $tested = $family->filter(fn ($d) => $runs->get($d->strategy_version_id)?->status === TestRunStatus::Done);

        return VersionComparison::of($tested->map(fn ($d) => ['n' => $d->version->version_number, 'run' => $runs[$d->strategy_version_id], 'ir' => $d->ir])->values()->all(),
            $tested->count() > 1 ? self::moves($family) : []);
    }

    /** How far the market moved on each day, from the newest test that knows it (Sentinel result day_moves). */
    private static function moves(Collection $family): array
    {
        $run = StrategyTestRun::withChanges()->whereIn('strategy_version_id', $family->pluck('strategy_version_id'))
            ->where('kind', '!=', StrategyTestRun::EXAM)->where('status', TestRunStatus::Done)->whereNotNull('result->day_moves')->latest('id')->first(['id', 'result->day_moves as moves']);

        return $run ? (json_decode((string) $run->getAttributes()['moves'], true) ?: []) : [];
    }
}
