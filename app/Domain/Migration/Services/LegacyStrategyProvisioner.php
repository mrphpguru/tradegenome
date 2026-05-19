<?php

namespace App\Domain\Migration\Services;

use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 5 step 5a: ensures every user with ≥1 legacy trade has a
 * "Legacy Trades" strategy with version 1 active and ready to receive
 * migrated executions.
 *
 * Idempotent — re-running adds no duplicates. Safe to invoke before
 * every migration attempt as a setup step.
 *
 * The strategy name is fixed (`Legacy Trades`) and is the recognised
 * landing zone for migrated history. Trader can re-bucket trades into
 * other strategies later via a future UI; that's out of Phase 5 scope.
 */
final class LegacyStrategyProvisioner
{
    public const STRATEGY_NAME = 'Legacy Trades';

    /**
     * Provision for every user with ≥1 legacy trade.
     *
     * @return Collection<int, array{user: User, action: string, strategy_id: int}>
     */
    public function provisionAll(): Collection
    {
        $userIds = Trade::query()
            ->select('user_id')
            ->distinct()
            ->pluck('user_id');

        return User::query()
            ->whereIn('id', $userIds)
            ->orderBy('id')
            ->get()
            ->map(fn (User $user) => $this->provisionFor($user));
    }

    /**
     * Provision a single user. Returns the action taken: 'created',
     * 'already_exists', or 'no_legacy_trades' if the user has nothing
     * to migrate.
     *
     * @return array{user: User, action: string, strategy_id: ?int}
     */
    public function provisionFor(User $user): array
    {
        $hasTrades = Trade::query()->where('user_id', $user->id)->exists();
        if (! $hasTrades) {
            return ['user' => $user, 'action' => 'no_legacy_trades', 'strategy_id' => null];
        }

        $existing = Strategy::query()
            ->where('user_id', $user->id)
            ->where('name', self::STRATEGY_NAME)
            ->first();

        if ($existing !== null) {
            return ['user' => $user, 'action' => 'already_exists', 'strategy_id' => $existing->id];
        }

        $earliestOpenedAt = Trade::query()
            ->where('user_id', $user->id)
            ->whereNotNull('opened_at')
            ->min('opened_at');

        $effectiveFrom = $earliestOpenedAt !== null
            ? CarbonImmutable::parse($earliestOpenedAt)
            : CarbonImmutable::now();

        $strategy = DB::transaction(function () use ($user, $effectiveFrom) {
            $strategy = Strategy::create([
                'user_id'     => $user->id,
                'name'        => self::STRATEGY_NAME,
                'description' => 'Auto-provisioned during Phase 5 cutover to host migrated legacy trades. See docs/LEGACY_CUTOVER.md.',
            ]);

            StrategyVersion::create([
                'strategy_id'    => $strategy->id,
                'version_number' => 1,
                'is_active'      => true,
                'effective_from' => $effectiveFrom,
                'notes'          => 'Initial version — landing zone for migrated legacy trades.',
            ]);

            return $strategy;
        });

        return ['user' => $user, 'action' => 'created', 'strategy_id' => $strategy->id];
    }
}
