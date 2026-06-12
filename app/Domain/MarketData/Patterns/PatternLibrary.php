<?php

namespace App\Domain\MarketData\Patterns;

use App\Domain\MarketData\DTOs\OiMigrationView;

/**
 * The rule-defined OI pattern library (MD-3 Phase 4C). Each frame is evaluated against
 * all definitions; a frame can match several. Structure-classification patterns plus
 * composite wall/flow conditions. Known patterns now; discovered patterns later.
 */
final class PatternLibrary
{
    /** @return array<int, PatternDefinition> */
    public function all(): array
    {
        $step = fn (OiMigrationView $v) => $v->strikeStep;

        return [
            new PatternDefinition('Bullish Expansion', 'bull',
                'Both walls migrate up — the range is shifting higher.',
                ['Support wall up', 'Resistance wall up'],
                fn ($v) => $v->structure->classification === 'Bullish Expansion', 'structure'),

            new PatternDefinition('Bearish Expansion', 'bear',
                'Both walls migrate down — the range is shifting lower.',
                ['Support wall down', 'Resistance wall down'],
                fn ($v) => $v->structure->classification === 'Bearish Expansion', 'structure'),

            new PatternDefinition('Bullish Compression', 'bull',
                'Range compressing with a bullish lean (support firming under price).',
                ['Range compressing', 'Net bias positive'],
                fn ($v) => $v->structure->classification === 'Bullish Compression', 'structure'),

            new PatternDefinition('Bearish Compression', 'bear',
                'Range compressing with a bearish lean (resistance capping price).',
                ['Range compressing', 'Net bias negative'],
                fn ($v) => $v->structure->classification === 'Bearish Compression', 'structure'),

            new PatternDefinition('Fresh Put Wall', 'bull',
                'A significant fresh PE OI surge appeared (new support being written).',
                ['Adaptive PE OI-addition alert fired'],
                fn ($v) => $v->alerts->contains(fn ($a) => $a->type === 'OI addition' && $a->side === 'PE'), 'alert'),

            new PatternDefinition('Fresh Call Wall', 'bear',
                'A significant fresh CE OI surge appeared (new resistance being written).',
                ['Adaptive CE OI-addition alert fired'],
                fn ($v) => $v->alerts->contains(fn ($a) => $a->type === 'OI addition' && $a->side === 'CE'), 'alert'),

            new PatternDefinition('ATM Shift Up', 'bull',
                'The ATM strike migrated up by at least one strike.',
                ['ATM shift ≥ 1 strike up'],
                fn ($v) => ($v->structure->atmShift ?? 0) >= $step($v), 'alert'),

            new PatternDefinition('ATM Shift Down', 'bear',
                'The ATM strike migrated down by at least one strike.',
                ['ATM shift ≥ 1 strike down'],
                fn ($v) => ($v->structure->atmShift ?? 0) <= -$step($v), 'alert'),

            new PatternDefinition('Resistance Migration Up', 'bull',
                'Call writers retreat higher — the resistance wall moves up.',
                ['Call wall shift ≥ 1 strike up'],
                fn ($v) => ($v->structure->callWall->shift ?? 0) >= $step($v)),

            new PatternDefinition('Resistance Migration Down', 'bear',
                'Call writers stack lower — the resistance wall moves down.',
                ['Call wall shift ≥ 1 strike down'],
                fn ($v) => ($v->structure->callWall->shift ?? 0) <= -$step($v)),

            new PatternDefinition('Support Migration Up', 'bull',
                'Put writers move support higher under price.',
                ['Put wall shift ≥ 1 strike up'],
                fn ($v) => ($v->structure->putWall->shift ?? 0) >= $step($v)),

            new PatternDefinition('Support Weakening', 'bear',
                'Support erodes — put wall slips down or net put unwinding.',
                ['Put wall down, or put unwinding > put writing'],
                fn ($v) => ($v->structure->putWall->shift ?? 0) <= -$step($v) || $v->flow->peUnwound > $v->flow->peWritten),

            new PatternDefinition('Put Writing Dominant', 'bull',
                'Net put writing exceeds call writing — support building.',
                ['Net PE OI added > Net CE OI added'],
                fn ($v) => $v->flow->netPe > $v->flow->netCe && $v->flow->netPe > 0),

            new PatternDefinition('Call Writing Dominant', 'bear',
                'Net call writing exceeds put writing — resistance building.',
                ['Net CE OI added > Net PE OI added'],
                fn ($v) => $v->flow->netCe > $v->flow->netPe && $v->flow->netCe > 0),
        ];
    }

    public function find(string $name): ?PatternDefinition
    {
        foreach ($this->all() as $def) {
            if ($def->name === $name) {
                return $def;
            }
        }

        return null;
    }
}
