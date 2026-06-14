<?php

namespace App\Domain\Validation\Position;

/**
 * How a strategy's size is entered and unwound (Validation context, P3-M1). The permanent model
 * owns three things — entry allocation, exit allocation (an ordered ladder of tranches that sum
 * to the entry), and position-wide overlays. It deliberately does NOT own *risk sizing* (how the
 * entry quantity is derived from capital/risk); that is a separate concern and a future
 * extension point — for M1 the entry quantity is an explicit count.
 *
 * The stored JSON is the full generic shape so future tranches (T2/T3, ATR targets, trailing
 * runners) slot in without a migration. M1 only reads the implemented subset:
 *   - one explicit entry quantity,
 *   - at most one partial target (in points),
 *   - a remainder runner that exits on the strategy signal.
 *
 * Stored generic shape:
 *   {
 *     "entry":   { "quantity": 3, "unit": "lots" },
 *     "exits":   [ { "allocation": {"mode":"fixed","value":2},
 *                    "trigger": {"type":"target","basis":"points","value":20} },
 *                  { "allocation": {"mode":"remainder"},
 *                    "trigger": {"type":"signal"} } ],
 *     "overlays": []          // reserved (breakeven/stop/trail) — not populated in M1
 *   }
 */
final readonly class PositionPlan
{
    public function __construct(
        public int $entryQuantity,
        public string $entryUnit,
        public ?PartialTarget $partial,
    ) {}

    /** Parse the stored generic JSON. Null/empty/invalid → no plan (legacy single-unit). */
    public static function fromArray(?array $data): ?self
    {
        $qty = (int) ($data['entry']['quantity'] ?? 0);
        if ($data === null || $data === [] || $qty < 1) {
            return null;
        }

        return new self(
            entryQuantity: $qty,
            entryUnit: (string) ($data['entry']['unit'] ?? 'lots'),
            partial: self::firstPartialTarget($data['exits'] ?? [], $qty),
        );
    }

    /** The quantity left running after the partial is booked (the remainder runner). */
    public function runnerQuantity(): int
    {
        return $this->entryQuantity - ($this->partial?->quantity ?? 0);
    }

    public function hasPartial(): bool
    {
        return $this->partial !== null;
    }

    /** Round-trip to the generic stored shape (M1 always emits the remainder runner on signal). */
    public function toArray(): array
    {
        $exits = [];
        if ($this->partial !== null) {
            $exits[] = [
                'allocation' => ['mode' => 'fixed', 'value' => $this->partial->quantity],
                'trigger' => ['type' => 'target', 'basis' => 'points', 'value' => $this->partial->points],
            ];
        }
        $exits[] = [
            'allocation' => ['mode' => 'remainder'],
            'trigger' => ['type' => 'signal'],
        ];

        return [
            'entry' => ['quantity' => $this->entryQuantity, 'unit' => $this->entryUnit],
            'exits' => $exits,
            'overlays' => [],
        ];
    }

    /**
     * First target tranche in the exit ladder, if any. M1 honours a single partial that leaves a
     * non-empty runner; anything that would book the whole position is ignored (no runner).
     */
    private static function firstPartialTarget(array $exits, int $entryQuantity): ?PartialTarget
    {
        foreach ($exits as $tranche) {
            if (($tranche['trigger']['type'] ?? null) !== 'target') {
                continue;
            }
            $qty = (int) ($tranche['allocation']['value'] ?? 0);
            $points = (float) ($tranche['trigger']['value'] ?? 0);
            if ($qty >= 1 && $qty < $entryQuantity && $points > 0) {
                return new PartialTarget($qty, $points);
            }

            return null;
        }

        return null;
    }
}
