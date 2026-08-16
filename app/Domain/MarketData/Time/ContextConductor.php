<?php

namespace App\Domain\MarketData\Time;

use App\Domain\MarketData\Time\Exceptions\InvalidContextTransition;
use App\Domain\MarketData\Time\Exceptions\StaleContextVersion;
use App\Domain\MarketData\Time\Models\MarketContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The lifecycle of a research cursor: create it, load it, move it.
 *
 * Orchestration only. It never reads market data — it decides WHEN, and PointInTimeMarketData
 * answers WHAT WAS VISIBLE THEN. Keeping those apart is what stops this from quietly growing into
 * a second market-data reader.
 *
 * Every mutation is guarded by the caller's expected version, so two windows driving one context
 * cannot silently overwrite each other. There is no force/overwrite path: a stale writer is told
 * so and reloads.
 */
final class ContextConductor
{
    public function __construct(
        private readonly CalendarStepper $stepper,
        private readonly MarketContextBinding $binding,
    ) {}

    /** A cursor fixed at a historical instant. */
    public function createReplay(CarbonImmutable $cursorUtc, string $universe): MarketContext
    {
        return $this->create(ContextMode::Replay, $cursorUtc, $universe);
    }

    /** A cursor that tracks the moving present. Its stored cursor is only a creation-time marker. */
    public function createLive(string $universe): MarketContext
    {
        return $this->create(ContextMode::Live, CarbonImmutable::now('UTC'), $universe);
    }

    public function create(ContextMode $mode, CarbonImmutable $cursorUtc, string $universe): MarketContext
    {
        return MarketContext::create([
            'mode' => $mode,
            'cursor_utc' => $cursorUtc->utc(),
            'universe' => $universe,
            'version' => 1,
        ])->refresh();
    }

    public function load(int $id): MarketContext
    {
        return MarketContext::query()->findOrFail($id);
    }

    /** Load and bind in one step — what a request does when it is handed a context id. */
    public function bind(int $id): MarketContext
    {
        $context = $this->load($id);
        $this->binding->bind($context);

        return $context;
    }

    /**
     * Move the cursor to an explicit instant.
     *
     * @throws StaleContextVersion       when another writer has moved on
     * @throws InvalidContextTransition  when the context is LIVE
     */
    public function setCursor(MarketContext $context, CarbonImmutable $cursorUtc, int $expectedVersion): MarketContext
    {
        $this->assertMovable($context);

        return $this->commit($context, $cursorUtc->utc(), $expectedVersion);
    }

    public function advance(MarketContext $context, StepInterval $interval, int $steps, int $expectedVersion): MarketContext
    {
        $this->assertMovable($context);

        return $this->commit(
            $context,
            $this->stepper->step($context->cursor(), $interval, abs($steps), $context->universe),
            $expectedVersion,
        );
    }

    public function rewind(MarketContext $context, StepInterval $interval, int $steps, int $expectedVersion): MarketContext
    {
        $this->assertMovable($context);

        return $this->commit(
            $context,
            $this->stepper->step($context->cursor(), $interval, -abs($steps), $context->universe),
            $expectedVersion,
        );
    }

    /**
     * Conditional update on (id, version). One statement, so the check and the write cannot be
     * interleaved by a concurrent writer the way a read-then-write would allow.
     */
    private function commit(MarketContext $context, CarbonImmutable $cursorUtc, int $expectedVersion): MarketContext
    {
        $affected = DB::table('market_contexts')
            ->where('id', $context->id)
            ->where('version', $expectedVersion)
            ->update([
                'cursor_utc' => $cursorUtc->format('Y-m-d H:i:s'),
                'version' => $expectedVersion + 1,
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            $actual = (int) DB::table('market_contexts')->where('id', $context->id)->value('version');

            throw new StaleContextVersion($context->id, $expectedVersion, $actual);
        }

        $fresh = $context->fresh();
        $this->binding->bind($fresh);

        return $fresh;
    }

    private function assertMovable(MarketContext $context): void
    {
        if (! $context->isReplay()) {
            throw InvalidContextTransition::cannotMoveLiveCursor($context->id);
        }
    }
}
