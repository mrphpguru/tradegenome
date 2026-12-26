<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\StrategyFamily;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\TestRunWake;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * "What each change did on its own" (mockup 128): when a version changed two or more settings, Sentinel tests the version
 * it came from with each single change, after every waiting test. Never an official test, never a verdict; the runs hang on
 * the new version (kind 'change') and go with it.
 */
final class QueueChangeChecks
{
    public const MAX = 8;

    public function __construct(private readonly RuleChanges $changes)
    {
    }

    /** The rule of a check, as Sentinel reads it (the export's shape, `check` = this rule is in no list). */
    public static function file(int $runId): string
    {
        return DecideRuleDraft::exportDir().'/changes/run-'.$runId.'.json';
    }

    /** @return int how many checks were queued */
    public function __invoke(StrategyVersion $version, string $market, ?User $by = null): int
    {
        $draft = LabRuleDraft::with('version')->where('strategy_version_id', $version->id)->where('status', LabDraftStatus::Approved)->whereNull('archived_at')->latest('id')->first();
        if (! $draft || ($draft->ir['market'] ?? null) !== $market) {
            return 0;
        }
        $base = StrategyFamily::base($draft, StrategyFamily::of($draft));
        $test = $base ? StrategyFamily::runs(collect([$base]))->first() : null;
        if ($test?->status !== TestRunStatus::Done || RuleEngine::outdated($test->fresh())) {  // an older engine's result can't be compared with today's
            return 0;
        }
        $each = $this->measurable($this->changes->between($base->ir, $draft->ir));
        if ($each === []) {
            return 0;
        }

        return DB::transaction(function () use ($version, $market, $by, $base, $each) {
            StrategyVersion::whereKey($version->id)->lockForUpdate()->first();  // pressed twice: the second press finds the first one's checks
            $made = StrategyTestRun::withChanges()->where('strategy_version_id', $version->id)->where('kind', StrategyTestRun::CHANGE)->get();
            $good = $made->filter(fn ($r) => self::current($r, $base->strategy_version_id));
            if ($good->isNotEmpty() && ! $good->contains('status', TestRunStatus::Failed)) {
                return 0;
            }
            $made->each(function ($r) {
                File::delete(self::file($r->id));
                $r->delete();
            });
            foreach ($each as $c) {
                $run = StrategyTestRun::create(['strategy_version_id' => $version->id, 'market' => $market, 'period' => 'all', 'kind' => StrategyTestRun::CHANGE,
                    'status' => TestRunStatus::Queued, 'requested_by' => $by?->id,
                    'change' => ['label' => $c['label'], 'new' => $c['new'], 'base' => $base->strategy_version_id, 'engine' => RuleEngine::version()]]);
                File::ensureDirectoryExists(dirname(self::file($run->id)));
                File::put(self::file($run->id), json_encode(['check' => true, 'version_id' => $version->id, 'ir' => $c['ir']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            TestRunWake::ring();

            return count($each);
        });
    }

    /** One change alone needs no check: the new version is its check. @return list<array<string, mixed>> */
    public static function measurable(array $changes): array
    {
        $each = array_values(array_filter($changes, fn ($c) => $c['ir'] !== null));

        return count($changes) > 1 && count($each) > 1 && count($each) <= self::MAX ? $each : [];
    }

    /** Made for the change from this version, by today's rule engine. */
    public static function current(StrategyTestRun $run, int $baseVersion): bool
    {
        return ($run->change['base'] ?? null) === $baseVersion && ($run->change['engine'] ?? null) === RuleEngine::version();
    }
}
