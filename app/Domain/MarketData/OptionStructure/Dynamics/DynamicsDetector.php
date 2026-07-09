<?php

namespace App\Domain\MarketData\OptionStructure\Dynamics;

use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Facts\OptionFact;
use App\Domain\MarketData\OptionStructure\Facts\OptionFactId;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;

/**
 * Layer 2 · Dynamics (docs/option-structure-engine/01, 08 §5b). Detects the state transitions traders
 * actually care about — a wall migrated, spot crossed a wall — by comparing consecutive captures.
 *
 * Rule 20 (Derived Facts Only) + Rule 21 (No layer skipping): this reads ONLY the immutable Primary
 * Facts from the store. It never touches PrimitiveBuilder and never touches a raw OptionChainCapture —
 * it imports neither. Every dynamics fact carries `derived_from` edges to the primary facts it read.
 * Confirmed at the later capture, so it is look-ahead-free.
 */
final class DynamicsDetector
{
    /**
     * Detect dynamics at the capture `$ctx->formedAtIndex`, comparing it with the previous capture.
     *
     * @return OptionFact[]
     */
    public function detect(EmitContext $ctx): array
    {
        $curr = $ctx->formedAtIndex;
        $prev = $curr - 1;
        if ($prev < 0) {
            return [];
        }

        $facts = $this->primaryFacts($ctx->underlying, $ctx->series, $ctx->cadence, [$prev, $curr]);
        $out = [];

        $out[] = $this->wallMigration($facts, $prev, $curr, OptionFactType::CallWall, 'call', $ctx);
        $out[] = $this->wallMigration($facts, $prev, $curr, OptionFactType::PutWall, 'put', $ctx);
        $out[] = $this->spotCross($facts, $prev, $curr, OptionFactType::CallWall, 'call', 'above', 'bullish', $ctx);
        $out[] = $this->spotCross($facts, $prev, $curr, OptionFactType::PutWall, 'put', 'below', 'bearish', $ctx);

        return array_values(array_filter($out));
    }

    /** A wall that changed strike between the two captures. */
    private function wallMigration(array $facts, int $prev, int $curr, OptionFactType $wall, string $side, EmitContext $ctx): ?OptionFact
    {
        $from = $this->price($facts, $prev, $wall);
        $to = $this->price($facts, $curr, $wall);
        if ($from === null || $to === null || $from === $to) {
            return null;
        }

        return $this->fact(OptionFactType::WallMigration, $ctx,
            priceRef: $this->level($to),
            direction: null,
            attributes: ['side' => $side, 'from' => $from, 'to' => $to, 'moved' => $to > $from ? 'up' : 'down'],
            derivedFrom: [$this->id($facts, $prev, $wall), $this->id($facts, $curr, $wall)],
        );
    }

    /** Spot crossing a wall between the two captures (resistance failed above / support failed below). */
    private function spotCross(array $facts, int $prev, int $curr, OptionFactType $wall, string $side, string $way, string $direction, EmitContext $ctx): ?OptionFact
    {
        $spotPrev = $this->price($facts, $prev, OptionFactType::SpotPosition);
        $spotCurr = $this->price($facts, $curr, OptionFactType::SpotPosition);
        $level = $this->price($facts, $curr, $wall);
        if ($spotPrev === null || $spotCurr === null || $level === null) {
            return null;
        }

        $crossed = $way === 'above' ? ($spotPrev <= $level && $spotCurr > $level) : ($spotPrev >= $level && $spotCurr < $level);
        if (! $crossed) {
            return null;
        }

        return $this->fact(OptionFactType::SpotCross, $ctx,
            priceRef: $this->level($level),
            direction: $direction,
            attributes: ['wall' => $side, 'way' => $way, 'level' => $level],
            derivedFrom: array_filter([$this->id($facts, $prev, OptionFactType::SpotPosition), $this->id($facts, $curr, OptionFactType::SpotPosition), $this->id($facts, $curr, $wall)]),
        );
    }

    /**
     * Primary facts for the given capture indices, keyed [index][fact_type] — read from the STORE only.
     *
     * @return array<int,array<string,OptionStructureFact>>
     */
    private function primaryFacts(string $underlying, ?string $series, string $cadence, array $indices): array
    {
        $rows = OptionStructureFact::query()
            ->where('underlying', strtoupper($underlying))
            ->when($series !== null, fn ($q) => $q->where('series', $series), fn ($q) => $q->whereNull('series'))
            ->where('cadence', $cadence)
            ->whereIn('formed_at_index', $indices)
            ->where('layer', 1)
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $map[$r->formed_at_index][$r->fact_type->value] = $r;
        }

        return $map;
    }

    private function price(array $facts, int $index, OptionFactType $type): ?float
    {
        $f = $facts[$index][$type->value] ?? null;

        return $f?->price_ref['values']['price'] ?? null;
    }

    private function id(array $facts, int $index, OptionFactType $type): ?string
    {
        return ($facts[$index][$type->value] ?? null)?->fact_id;
    }

    private function level(float $price): array
    {
        return ['shape' => 'level', 'values' => ['price' => $price]];
    }

    private function fact(OptionFactType $type, EmitContext $ctx, ?array $priceRef, ?string $direction, array $attributes, array $derivedFrom): OptionFact
    {
        $factId = OptionFactId::for($type, $ctx->underlying, $ctx->series, $ctx->cadence, $ctx->formedAtIndex, $priceRef, $ctx->primitivesVersion, $ctx->bandConfigVersion, $direction);

        return new OptionFact(
            factId: $factId, factType: $type,
            underlying: $ctx->underlying, series: $ctx->series, cadence: $ctx->cadence,
            formedAtIndex: $ctx->formedAtIndex, formedAtTs: $ctx->formedAtTs,
            confirmedAtIndex: $ctx->formedAtIndex, confirmedAtTs: $ctx->formedAtTs,
            priceRef: $priceRef, attributes: $attributes,
            primitivesVersion: $ctx->primitivesVersion, bandConfigVersion: $ctx->bandConfigVersion, schemaVersion: $ctx->schemaVersion,
            direction: $direction, derivedFrom: array_values($derivedFrom), derivationRunId: $ctx->derivationRunId,
        );
    }
}
