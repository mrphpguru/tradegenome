<?php

namespace App\Domain\Validation\Inspector;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyDraft;

/**
 * Clones a locked StrategyDefinition into a fresh, editable StrategyDraft so "Adjust Strategy
 * Rules" can drop the trader straight onto the wizard's rules step (TI-1). The locked strategy
 * and its thesis stay immutable — this is a new iteration, not a mutation. Reverses the engine
 * ruleset back to the wizard's friendly shape (lifting session time-gates out of entry/exit) and
 * copies the position plan + thesis so the draft is coherent.
 */
final class DefinitionToDraft
{
    public const RULES_STEP = 5;

    public function clone(StrategyDefinition $strategy, int $userId): StrategyDraft
    {
        $ruleset = $strategy->ruleset ?? [];

        return StrategyDraft::create(array_merge([
            'user_id' => $userId,
            'name' => $strategy->name.' (copy)',
            'instrument' => strtoupper((string) ($strategy->instrument_scope[0] ?? '')),
            'timeframe' => $strategy->timeframe,
            'direction' => $ruleset['direction'] ?? 'bull',
            'style' => $strategy->style?->value ?? 'intraday',
            'rules' => $this->reverseRules($ruleset),
            'position_plan' => $strategy->position_plan,
            'current_step' => self::RULES_STEP,
        ], $this->thesisFields($strategy)));
    }

    /** Engine ruleset → the wizard's friendly rules + session block. */
    private function reverseRules(array $ruleset): array
    {
        $indicators = [];
        foreach ($ruleset['indicators'] ?? [] as $def) {
            $indicators[] = ['fn' => $def['fn'] ?? 'ema', 'input' => $def['input'] ?? 'close', 'period' => $def['period'] ?? 20];
        }

        $session = ['enterAfter' => null, 'noEntryAfter' => null, 'squareOffAt' => null];

        [$entryMode, $entryConditions] = $this->reverseGroup($ruleset['entry'] ?? [], $session, entry: true);

        $exit = $ruleset['exit'] ?? [];
        [$sigMode, $sigConditions] = isset($exit['signal'])
            ? $this->reverseGroup($exit['signal'], $session, entry: false)
            : ['any', []];

        return [
            'indicators' => $indicators,
            'entry' => ['mode' => $entryMode, 'conditions' => $entryConditions],
            'exit' => [
                'signal' => ['mode' => $sigMode, 'conditions' => $sigConditions],
                'stop' => $this->reverseBarrier($exit['stop'] ?? null),
                'target' => $this->reverseBarrier($exit['target'] ?? null),
                'time' => isset($exit['time']['bars'])
                    ? ['enabled' => true, 'bars' => (int) $exit['time']['bars']]
                    : ['enabled' => false, 'bars' => null],
            ],
            'session' => $session,
        ];
    }

    /**
     * Reverse one all/any group, lifting time-gates into $session (by reference) and unwrapping
     * the transformer's nested-group form. @return array{0:string,1:array<int,array>}
     */
    private function reverseGroup(array $node, array &$session, bool $entry): array
    {
        $mode = isset($node['any']) ? 'any' : 'all';
        $children = $node[$mode] ?? [];
        $conditions = [];
        $nested = null;

        foreach ($children as $child) {
            if (($child['left'] ?? null) === 'time') {
                $this->liftTimeGate($child, $session, $entry);
            } elseif (isset($child['all']) || isset($child['any'])) {
                $nested = $child;
            } elseif (isset($child['consecutive'])) {
                $conditions[] = $this->reverseConsecutive($child);
            } else {
                $conditions[] = $this->reverseComparison($child);
            }
        }

        // Wrapped form: the real user group is the nested one; the outer only carried time gates.
        if ($nested !== null) {
            $innerMode = isset($nested['any']) ? 'any' : 'all';
            $inner = [];
            foreach ($nested[$innerMode] ?? [] as $c) {
                $inner[] = isset($c['consecutive']) ? $this->reverseConsecutive($c) : $this->reverseComparison($c);
            }

            return [$innerMode, $inner];
        }

        return [$mode, $conditions];
    }

    private function liftTimeGate(array $node, array &$session, bool $entry): void
    {
        $clock = sprintf('%02d:%02d', intdiv((int) $node['right'], 100), (int) $node['right'] % 100);
        $before = in_array($node['op'] ?? '', ['lt', 'lte'], true);

        if (! $entry) {
            $session['squareOffAt'] = $clock;
        } elseif ($before) {
            $session['noEntryAfter'] = $clock;
        } else {
            $session['enterAfter'] = $clock;
        }
    }

    private function reverseComparison(array $node): array
    {
        $right = $node['right'] ?? '';
        $isNum = is_numeric($right);

        return [
            'left' => $node['left'] ?? 'close',
            'op' => $node['op'] ?? 'gt',
            'right' => $isNum ? '' : (string) $right,
            'rightNum' => $isNum ? $right : '',
            'consecutive' => false,
            'bars' => 2,
        ];
    }

    private function reverseConsecutive(array $node): array
    {
        $row = $this->reverseComparison($node['consecutive']['condition'] ?? []);
        $row['consecutive'] = true;
        $row['bars'] = (int) ($node['consecutive']['bars'] ?? 2);

        return $row;
    }

    private function reverseBarrier(?array $b): array
    {
        if ($b === null) {
            return ['type' => 'none'];
        }
        if (isset($b['points'])) {
            return ['type' => 'points', 'value' => $b['points']];
        }
        if (isset($b['pct'])) {
            return ['type' => 'pct', 'value' => $b['pct']];
        }
        if (isset($b['atr'])) {
            return ['type' => 'atr', 'ref' => $b['atr'], 'mult' => $b['mult'] ?? 1];
        }

        return ['type' => 'none'];
    }

    /** Copy the locked thesis so the cloned draft is coherent (best-effort). */
    private function thesisFields(StrategyDefinition $strategy): array
    {
        $thesis = $strategy->thesis;
        if ($thesis === null) {
            return [];
        }
        $regime = $thesis->regime_expectation ?? [];

        return [
            'intent' => $thesis->intent?->value,
            'edge_thesis' => $thesis->edge_thesis?->value,
            'frequency_expectation' => $thesis->frequency_expectation?->value,
            'holding_expectation' => $thesis->holding_expectation?->value,
            'regime_works' => $regime['works'] ?? [],
            'regime_avoid' => $regime['avoid'] ?? [],
            'failure_criteria' => $thesis->failure_criteria,
            'capital_plan' => $thesis->capital_plan,
            'confidence' => $thesis->confidence,
            'predicted_failure' => $thesis->predicted_failure?->value,
            'expectations' => $thesis->expectations,
        ];
    }
}
