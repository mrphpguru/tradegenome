<?php

namespace App\Domain\MarketData\OptionStructure\Conditions;

use App\Domain\MarketData\CrossEngine\ConditionEvidence;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;

/**
 * Layer 6 · Option Conditions (docs/option-structure-engine/12; FACT_CATALOG). Declarative consumers of
 * the fact graph: each condition reads immutable option facts as-of a capture and returns a boolean.
 *
 * Conditions consume FACTS ONLY — never raw IV, never a rebuilt primitive, never chain data (if a
 * detector read raw IV again, Rule 22 would already be broken). As-of-T: only facts with
 * `confirmed_at_index <= $asOf` are visible, so there is no look-ahead. Pure Facts → boolean.
 */
final class OptionConditionEvaluator
{
    /** @param array<string,mixed> $cond */
    public function holds(array $cond, string $underlying, ?string $series, string $cadence, int $asOf): bool
    {
        return match ($cond['type']) {
            'archetype_is' => ($this->latest(OptionFactType::Archetype, $underlying, $series, $cadence, $asOf)?->attributes['archetype_id'] ?? null) === $cond['archetype'],
            'spot_crossed' => $this->eventAt(OptionFactType::SpotCross, $underlying, $series, $cadence, $asOf, fn ($f) => ($cond['direction'] ?? null) === null || ($f->direction instanceof \BackedEnum ? $f->direction->value : $f->direction) === $cond['direction']),
            'wall_migrated' => $this->eventAt(OptionFactType::WallMigration, $underlying, $series, $cadence, $asOf, fn ($f) => ($cond['moved'] ?? null) === null || ($f->attributes['moved'] ?? null) === $cond['moved']),
            'pcr_above' => ($v = $this->value(OptionFactType::Pcr, 'pcr', $underlying, $series, $cadence, $asOf)) !== null && $v > (float) $cond['value'],
            'pcr_below' => ($v = $this->value(OptionFactType::Pcr, 'pcr', $underlying, $series, $cadence, $asOf)) !== null && $v < (float) $cond['value'],
            'spot_out_of_band' => (bool) ($this->latest(OptionFactType::SpotPosition, $underlying, $series, $cadence, $asOf)?->attributes['out_of_band'] ?? false),
            default => false,
        };
    }

    /**
     * The evidence behind an option condition as of a capture — the observed archetype / PCR / band /
     * event, not just the bool. `met` is taken from holds() so it never diverges from the backtester.
     *
     * @param array<string,mixed> $cond
     */
    public function explain(array $cond, string $underlying, ?string $series, string $cadence, int $asOf): ConditionEvidence
    {
        $met = $this->holds($cond, $underlying, $series, $cadence, $asOf);

        return match ($cond['type']) {
            'archetype_is' => ConditionEvidence::from(
                $met,
                'Structure is '.($this->latest(OptionFactType::Archetype, $underlying, $series, $cadence, $asOf)?->attributes['archetype_id'] ?? 'none').' · need '.($cond['archetype'] ?? '—'),
            ),
            'pcr_above', 'pcr_below' => $this->explainPcr($met, $cond, $underlying, $series, $cadence, $asOf),
            'spot_crossed' => ConditionEvidence::from($met, $met ? 'Spot crossed a wall at this capture' : 'No spot/wall cross at this capture'),
            'wall_migrated' => ConditionEvidence::from($met, $met ? 'A wall migrated at this capture' : 'No wall migration at this capture'),
            'spot_out_of_band' => ConditionEvidence::from($met, $met ? 'Spot is out of the value band' : 'Spot is within the value band'),
            default => ConditionEvidence::from($met, 'Evaluated'),
        };
    }

    /** @param array<string,mixed> $cond */
    private function explainPcr(bool $met, array $cond, string $underlying, ?string $series, string $cadence, int $asOf): ConditionEvidence
    {
        $v = $this->value(OptionFactType::Pcr, 'pcr', $underlying, $series, $cadence, $asOf);
        if ($v === null) {
            return ConditionEvidence::noData('No PCR fact at this capture');
        }

        $t = (float) $cond['value'];
        $op = $cond['type'] === 'pcr_above' ? '>' : '<';
        $gap = abs($t - $v);
        $suffix = $met ? '' : ' ('.number_format($gap, 2).' away)';

        return ConditionEvidence::from($met, 'PCR '.number_format($v, 2)." · need {$op} ".number_format($t, 2).$suffix, $met ? null : $gap);
    }

    /** The most recent fact of a type at or before the as-of capture (a state read). */
    private function latest(OptionFactType $type, string $underlying, ?string $series, string $cadence, int $asOf): ?OptionStructureFact
    {
        return $this->scope($type, $underlying, $series, $cadence)
            ->where('confirmed_at_index', '<=', $asOf)
            ->orderByDesc('confirmed_at_index')
            ->first();
    }

    /** An event fact of a type occurring exactly at the as-of capture, matching a predicate. */
    private function eventAt(OptionFactType $type, string $underlying, ?string $series, string $cadence, int $asOf, callable $matches): bool
    {
        return $this->scope($type, $underlying, $series, $cadence)
            ->where('confirmed_at_index', $asOf)
            ->get()
            ->contains($matches);
    }

    private function value(OptionFactType $type, string $key, string $underlying, ?string $series, string $cadence, int $asOf): ?float
    {
        $v = $this->latest($type, $underlying, $series, $cadence, $asOf)?->attributes[$key] ?? null;

        return $v === null ? null : (float) $v;
    }

    private function scope(OptionFactType $type, string $underlying, ?string $series, string $cadence)
    {
        return OptionStructureFact::query()
            ->where('underlying', strtoupper($underlying))
            ->when($series !== null, fn ($q) => $q->where('series', $series), fn ($q) => $q->whereNull('series'))
            ->where('cadence', $cadence)
            ->where('fact_type', $type->value);
    }
}
