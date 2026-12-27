<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\SearchDesk;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\TestRunWake;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/** Queues "Find a better version" for Sentinel (mockup 129): the settings and values chosen, the days, the hidden exam. */
final class StartSearch
{
    public function __construct(private readonly SearchDesk $desk, private readonly SearchSpace $space)
    {
    }

    /** @param  array<string, list<int>>  $on  setting id => the values it may try; none = kept as it is */
    public function __invoke(LabRuleDraft $draft, array $on, ?User $by = null): StrategySearch
    {
        $plan = $this->plan($draft, $on);

        return DB::transaction(function () use ($draft, $by, $plan) {
            StrategyVersion::whereKey($draft->strategy_version_id)->lockForUpdate()->first();  // pressed twice: one search
            $open = StrategySearch::where('strategy_version_id', $draft->strategy_version_id)->whereIn('status', [SearchStatus::Queued, SearchStatus::Running])->first();
            if ($open) {
                return $open;
            }
            $s = StrategySearch::create(['strategy_version_id' => $draft->strategy_version_id, 'market' => $plan['market'], 'status' => SearchStatus::Queued,
                'plan' => $plan, 'learn_from' => $plan['learn']['from'], 'learn_to' => $plan['learn']['to'], 'requested_by' => $by?->id]);
            File::ensureDirectoryExists(StrategySearch::folder());
            File::put($s->planFile(), json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            TestRunWake::ring();

            return $s;
        });
    }

    /** What a search would do: Sentinel's whole input. Also used for a trial run, which records nothing (`strategy:searches plan`). */
    public function plan(LabRuleDraft $draft, array $on): array
    {
        $d = $this->desk->of($draft) ?? throw new InvalidArgumentException('This version needs a finished backtest with option prices first.');
        $chosen = [];
        foreach ($d['space'] as $s) {
            $chosen[$s['id']] = array_values(array_intersect(array_keys($s['values']), $on[$s['id']] ?? []));
        }
        if (array_sum(SearchDesk::count($d['space'], $chosen)) === 0) {
            throw new InvalidArgumentException('Choose something to try.');
        }
        $c = SearchSpace::config();
        if (OptionCatalog::held($draft->version->ir)) {
            throw new InvalidArgumentException('Find a better version is being built for trades held over many days. The backtest works already.');
        }
        if ($d['days']['priced'] < $c['checks']['min_days']) {
            throw new InvalidArgumentException('Only '.$d['days']['priced'].' trades have a result so far. A search needs at least '.$c['checks']['min_days'].', or it would only find luck.');
        }
        if (SearchDesk::already($draft, $chosen, $d['days'])) {
            throw new InvalidArgumentException('These values were already tried on the same days, so the answer would be the same. Choose other values.');
        }

        return ['name' => $draft->ir['name'] ?? '', 'market' => $draft->ir['market'], 'ir' => RuleChanges::normal($draft->ir),
            'settings' => array_map(fn ($s) => $s + ['chosen' => $chosen[$s['id']]], $d['space']), 'clashes' => $this->space->clashes($draft->ir, $d['space'], $chosen),
            'rounds' => $c['rounds'], 'checks' => $c['checks'], 'learn' => ['from' => $d['days']['from'], 'to' => $d['days']['to']],
            'exam' => $d['days']['exam'], 'further' => $d['further'], 'used' => $d['used'], 'failed' => array_column(SearchDesk::failed($draft), 'ir')];
    }
}
