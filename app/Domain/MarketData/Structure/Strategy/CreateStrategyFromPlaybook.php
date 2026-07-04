<?php

namespace App\Domain\MarketData\Structure\Strategy;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;

/**
 * Turns a house Playbook into a normal, editable Strategy Factory strategy (todo Phase A — Playbook
 * as a *source*, Strategy Factory as the destination). The Playbook is the starting point; the
 * created StrategyDefinition flows through the exact existing workflow (edit → backtest → forward →
 * deploy). The fact-query spec lives on `metadata_json.structure`; a strategy carrying it is a
 * price-structure (fact-based) strategy and backtests via the FactBacktester.
 */
final class CreateStrategyFromPlaybook
{
    public function create(string $playbookSlug, string $symbol, string $timeframe, User $user): StrategyDefinition
    {
        $playbook = PlaybookCatalog::get($playbookSlug);
        abort_if($playbook === null, 404, 'Unknown playbook.');

        return StrategyDefinition::create([
            'created_by' => $user->id,
            'influencer_id' => null,
            'name' => $this->dedupName($playbook->name, $user),
            'instrument_scope' => [strtoupper($symbol)],
            'timeframe' => $timeframe,
            'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded,
            'ruleset' => [],
            'metadata_json' => [
                'family' => 'structure_smc',
                'structure' => $playbook->toArray(),
                'from_playbook' => $playbookSlug,
                // Provenance — so a year from now this strategy is fully reproducible even as
                // playbooks and detectors evolve (todo).
                'provenance' => [
                    'created_from_playbook_id' => $playbookSlug,
                    'playbook_version' => PlaybookCatalog::VERSION,
                    'created_from_detector_versions' => $this->detectorVersions(),
                    'created_at' => now()->toDateTimeString(),
                ],
            ],
        ]);
    }

    /** @return array<string,string> a snapshot of the detector versions the facts were built under. */
    private function detectorVersions(): array
    {
        $out = ['schema' => (string) config('structure.schema_version')];
        foreach ((array) config('structure.detectors') as $name => $cfg) {
            $out[$name] = ($cfg['version'] ?? '?').'/'.($cfg['params_version'] ?? '?');
        }

        return $out;
    }

    private function dedupName(string $base, User $user): string
    {
        $name = "My {$base}";
        $taken = StrategyDefinition::query()->where('created_by', $user->id)->where('name', 'like', $name.'%')->pluck('name')->all();
        if (! in_array($name, $taken, true)) {
            return $name;
        }
        $i = 2;
        while (in_array("{$name} {$i}", $taken, true)) {
            $i++;
        }

        return "{$name} {$i}";
    }
}
