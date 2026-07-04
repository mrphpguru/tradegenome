<?php

namespace App\Livewire\Lab;

use App\Domain\MarketData\Structure\Strategy\Schema\FamilyConditionSchemaRegistry;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use App\Domain\Validation\Models\StrategyDefinition;
use Livewire\Component;

/**
 * The Structure Strategy Builder — the Definition tab for a fact-based strategy inside the existing
 * Strategy Factory (todo: "the first version of the Structure Strategy Builder", family-driven, not
 * playbook-specific). Edits the strategy's OWN spec (metadata_json.structure), never the source
 * playbook. The condition palette comes from the family's schema, so structure_option / behavior /
 * market_state plug in later with no UI change. Saving re-runs the existing FactBacktester (the
 * Backtest tab busts its cache on updated_at) — no candle scanning, no duplicate workflow.
 */
class StructureStrategyBuilder extends Component
{
    public StrategyDefinition $strategy;

    public string $specName = '';

    public string $direction = 'bullish';

    public string $logic = 'all';

    /** @var array<int,array{type:string,dir:string,lookback:int,enabled:bool}> */
    public array $entry = [];

    public float $stopPct = 0.4;

    public float $targetR = 2.0;

    public int $cooldown = 0;

    public ?array $provenance = null;

    public ?string $saved = null;

    public function mount(StrategyDefinition $strategy, FamilyConditionSchemaRegistry $registry): void
    {
        abort_unless($strategy->created_by === auth()->id(), 403);
        abort_if(empty($strategy->metadata_json['structure']), 404);

        $this->strategy = $strategy;
        $spec = StructureStrategy::fromArray($strategy->metadata_json['structure']);

        $this->specName = $spec->name;
        $this->direction = $spec->direction;
        $this->logic = $spec->logic;
        $this->entry = array_map(fn ($c) => [
            'type' => $c['type'], 'dir' => $c['dir'] ?? $spec->direction,
            'lookback' => (int) ($c['lookback'] ?? 10), 'enabled' => (bool) ($c['enabled'] ?? true),
        ], $spec->entry);
        $this->stopPct = $spec->stopPct;
        $this->targetR = $spec->targetR;
        $this->cooldown = $spec->cooldown;
        $this->provenance = $strategy->metadata_json['provenance'] ?? null;
    }

    private function schema(FamilyConditionSchemaRegistry $registry): array
    {
        $family = $this->strategy->metadata_json['family'] ?? 'structure_smc';

        return $registry->for($family)?->conditions() ?? [];
    }

    public function addCondition(FamilyConditionSchemaRegistry $registry): void
    {
        $first = $this->schema($registry)[0]['type'] ?? 'bos';
        $this->entry[] = ['type' => $first, 'dir' => $this->direction, 'lookback' => 5, 'enabled' => true];
    }

    public function removeCondition(int $i): void
    {
        unset($this->entry[$i]);
        $this->entry = array_values($this->entry);
    }

    public function save(): void
    {
        $this->validate([
            'direction' => 'required|in:bullish,bearish',
            'logic' => 'required|in:all,any',
            'stopPct' => 'numeric|min:0.05|max:20',
            'targetR' => 'numeric|min:0.1|max:20',
            'cooldown' => 'integer|min:0|max:500',
        ]);

        $spec = [
            'name' => $this->specName,
            'direction' => $this->direction,
            'logic' => $this->logic,
            'entry' => array_map(fn ($c) => [
                'type' => $c['type'], 'dir' => $c['dir'], 'lookback' => (int) $c['lookback'], 'enabled' => (bool) $c['enabled'],
            ], $this->entry),
            'risk' => ['stop_pct' => (float) $this->stopPct, 'target_r' => (float) $this->targetR, 'cooldown' => (int) $this->cooldown, 'max_concurrent' => 1],
        ];

        $meta = $this->strategy->metadata_json;
        $meta['structure'] = $spec;
        $this->strategy->update(['metadata_json' => $meta]); // touches updated_at → backtest cache busts

        $this->saved = now()->format('H:i:s');
        $this->dispatch('structure-strategy-saved');
    }

    public function render(FamilyConditionSchemaRegistry $registry)
    {
        $schema = $this->schema($registry);

        return view('livewire.lab.structure-strategy-builder', [
            'schema' => $schema,
            'schemaByType' => collect($schema)->keyBy('type'),
        ]);
    }
}
