<?php

namespace App\Domain\Validation\Library\Cloning;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Models\User;

/**
 * Shared clone mechanics (docs/strategy-lab/strategy-factory/03 §2): create a user-owned copy with
 * a deduped name and provenance, then copy the house thesis UNLOCKED so the trader can adjust it in
 * the Lab before locking. Subclasses supply only the family + the executable binding to copy.
 */
abstract class AbstractStrategyCloner implements StrategyCloner
{
    public function supportsClone(): bool
    {
        return true;
    }

    public function cloneInto(StrategyDefinition $house, User $user): StrategyDefinition
    {
        $clone = StrategyDefinition::create(array_merge([
            'created_by' => $user->id,
            'influencer_id' => null,
            'cloned_from_id' => $house->id,
            'name' => $this->dedupName($house->name, $user),
            'instrument_scope' => $house->instrument_scope,
            'timeframe' => $house->timeframe,
            'style' => $house->style,
            'status' => StrategyStatus::Encoded,
            'ruleset' => [],
        ], $this->bindingAttributes($house)));

        $this->copyThesis($house, $clone, $user);

        return $clone;
    }

    /** @return array<string,mixed> the executable binding (ruleset OR process_json) to copy. */
    abstract protected function bindingAttributes(StrategyDefinition $house): array;

    /** Copy the pre-registered thesis, unlocked, when the house entry has one (seeded entries may not). */
    protected function copyThesis(StrategyDefinition $house, StrategyDefinition $clone, User $user): void
    {
        $thesis = $house->thesis;
        if ($thesis === null) {
            return;
        }

        StrategyThesis::record($clone, $user, $thesis->toData(), lock: false);
    }

    protected function dedupName(string $base, User $user): string
    {
        $name = "My {$base}";
        $taken = StrategyDefinition::query()
            ->where('created_by', $user->id)
            ->where('name', 'like', $name.'%')
            ->pluck('name')
            ->all();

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
