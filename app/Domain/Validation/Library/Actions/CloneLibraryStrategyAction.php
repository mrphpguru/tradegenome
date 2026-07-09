<?php

namespace App\Domain\Validation\Library\Actions;

use App\Domain\Validation\Library\Cloning\ClonerRegistry;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The single write path of the Strategy Library (docs/strategy-lab/strategy-factory/03_CLONE_BRIDGE.md).
 * Authorizes (house entries only, supported family only), then dispatches to the family cloner inside
 * a transaction. Returns the new user-owned StrategyDefinition for the caller to redirect to.
 */
final class CloneLibraryStrategyAction
{
    public function __construct(private readonly ClonerRegistry $cloners) {}

    public function execute(StrategyDefinition $house, User $user): StrategyDefinition
    {
        // House/global entries only — never clone another user's strategy (ADR-002).
        abort_unless($house->created_by === null, 403);

        $family = ExecutionFamily::tryFrom((string) ($house->metadata_json['library']['family'] ?? ''));
        $cloner = $family !== null ? $this->cloners->for($family) : null;
        abort_if($cloner === null || ! $cloner->supportsClone(), 403, 'This strategy is not yet runnable in the Lab.');

        return DB::transaction(fn () => $cloner->cloneInto($house, $user));
    }
}
