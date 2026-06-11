<?php

namespace App\Domain\MarketData\Services\Commentary;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\DTOs\CommentaryResult;
use App\Domain\MarketData\DTOs\OiMigrationView;
use Carbon\CarbonImmutable;

/**
 * Deterministic, explainable commentary from the migration engine outputs only (MD-3
 * Phase 2). Every observation is evidence-gated — opportunities/risks only appear when
 * the migration data supports them, and never as a naked directional call. Confidence
 * reflects agreement between the score, structure, wall migration, ATM shift and PCR.
 */
final class RuleBasedCommentaryEngine implements CommentaryEngine
{
    public function generate(OiMigrationView $v): CommentaryResult
    {
        return new CommentaryResult(
            headline: $this->headline($v),
            summary: $this->summary($v),
            bullets: $this->bullets($v),
            opportunities: $this->opportunities($v),
            risks: $this->risks($v),
            confidence: $this->confidence($v),
            marketStructure: $v->structure->classification,
            generatedAt: CarbonImmutable::now(),
        );
    }

    private function headline(OiMigrationView $v): string
    {
        $call = $v->structure->callWall->shift;
        $put = $v->structure->putWall->shift;
        $step = $v->strikeStep;

        return match (true) {
            $v->structure->classification === 'Bullish Expansion'   => 'Bullish Expansion Detected',
            $v->structure->classification === 'Bearish Expansion'   => 'Bearish Repositioning',
            $v->structure->classification === 'Bullish Compression' => 'Range Compression — Bullish Lean',
            $v->structure->classification === 'Bearish Compression' => 'Range Compression — Bearish Lean',
            $call !== null && $call >= $step  => 'Resistance Migration Higher',
            $put !== null && $put <= -$step   => 'Support Weakening',
            $put !== null && $put >= $step    => 'Support Strengthening',
            $call !== null && $call <= -$step => 'Resistance Easing',
            default                           => 'Range-Bound Positioning',
        };
    }

    private function summary(OiMigrationView $v): string
    {
        $s = $v->structure;
        $sentences = [];

        $sentences[] = ($s->atmShift !== null && $s->atmShift != 0.0)
            ? "ATM shifted {$this->signed($s->atmShift)} points from the opening level."
            : 'ATM held near the opening level.';

        $pe = $v->supportByAddition->first();
        $callMoved = $s->callWall->shift !== null && $s->callWall->shift != 0.0;
        if ($pe && $pe->peDelta > 0 && $callMoved) {
            $sentences[] = "Put writers added {$this->oi($pe->peDelta)} at {$this->k($pe->strike)} while call writers migrated resistance from {$this->k($s->callWall->openStrike)} to {$this->k($s->callWall->curStrike)}.";
        } elseif ($pe && $pe->peDelta > 0) {
            $sentences[] = "Put writers added {$this->oi($pe->peDelta)} at {$this->k($pe->strike)}.";
        } elseif ($callMoved) {
            $sentences[] = "Call writers migrated resistance from {$this->k($s->callWall->openStrike)} to {$this->k($s->callWall->curStrike)}.";
        }

        $sentences[] = "Positioning indicates {$this->lower($s->classification)}.";

        $bias = $v->score->net > 15 ? 'positive' : ($v->score->net < -15 ? 'negative' : 'balanced');
        if ($s->putWall->curStrike !== null) {
            $sentences[] = "Current bias remains {$bias} while {$this->k($s->putWall->curStrike)} support holds.";
        }

        return implode(' ', array_slice($sentences, 0, 4));
    }

    /** @return array<int, string> */
    private function bullets(OiMigrationView $v): array
    {
        $s = $v->structure;
        $out = [];

        if ($s->atmShift !== null && $s->atmShift != 0.0) {
            $out[] = "ATM shifted {$this->signed($s->atmShift)} from open ({$this->k($s->openAtm)} → {$this->k($s->curAtm)}).";
        }
        if (($pe = $v->supportByAddition->first()) && $pe->peDelta > 0) {
            $out[] = "Largest PE OI addition at {$this->k($pe->strike)} (+{$this->oi($pe->peDelta)}).";
        }
        if (($ce = $v->resistanceByAddition->first()) && $ce->ceDelta > 0) {
            $out[] = "Largest CE OI addition at {$this->k($ce->strike)} (+{$this->oi($ce->ceDelta)}).";
        }
        if ($s->pcrChange !== null && $s->pcrChange != 0.0) {
            $dir = $s->pcrChange > 0 ? 'increased' : 'decreased';
            $out[] = "PCR {$dir} from {$s->pcrOpen} to {$s->pcrCur}.";
        }
        if ($s->callWall->shift !== null && $s->callWall->shift != 0.0) {
            $out[] = "Call wall migrated {$this->signed($s->callWall->shift)} (now {$this->k($s->callWall->curStrike)}).";
        }
        if ($s->putWall->shift !== null && $s->putWall->shift != 0.0) {
            $out[] = "Put wall migrated {$this->signed($s->putWall->shift)} (now {$this->k($s->putWall->curStrike)}).";
        }
        $out[] = $v->flow->bias.'.';

        return $out;
    }

    /** @return array<int, string> */
    private function opportunities(OiMigrationView $v): array
    {
        $s = $v->structure;
        $step = $v->strikeStep;
        $out = [];

        if ($v->score->net > 15) {
            if ($s->putWall->curStrike !== null) {
                $out[] = "Bullish continuation favored while {$this->k($s->putWall->curStrike)} support holds.";
            }
            if ($s->callWall->shift !== null && $s->callWall->shift >= $step && $s->callWall->curStrike !== null) {
                $out[] = "Breakout watch above the call wall at {$this->k($s->callWall->curStrike)}.";
            }
        } elseif ($v->score->net < -15) {
            if ($s->callWall->curStrike !== null) {
                $out[] = "Bearish continuation favored while {$this->k($s->callWall->curStrike)} resistance caps.";
            }
        } elseif ($s->callWall->curStrike !== null && $s->putWall->curStrike !== null) {
            $out[] = "Range trade between {$this->k($s->putWall->curStrike)} support and {$this->k($s->callWall->curStrike)} resistance.";
        }

        return $out;
    }

    /** @return array<int, string> */
    private function risks(OiMigrationView $v): array
    {
        $s = $v->structure;
        $out = [];

        if ($s->callWall->curOi > $s->callWall->openOi && $s->callWall->curStrike !== null) {
            $out[] = "Resistance strengthened at {$this->k($s->callWall->curStrike)} (CE OI {$this->oi($s->callWall->openOi)} → {$this->oi($s->callWall->curOi)}).";
        }
        if ($v->flow->peUnwound > $v->flow->peWritten) {
            $out[] = 'Put support weakened — net put unwinding across the chain.';
        }
        if ($s->pcrChange !== null && $s->pcrChange < 0) {
            $out[] = "PCR deteriorating ({$s->pcrOpen} → {$s->pcrCur}).";
        }
        if ($s->atmShift !== null && $s->atmShift < 0) {
            $out[] = 'ATM shifted lower since the open.';
        }

        return $out;
    }

    /**
     * 0–100 from: score/structure agreement (40%), wall-migration strength (20%),
     * ATM-shift magnitude (20%), PCR consistency (20%).
     */
    private function confidence(OiMigrationView $v): int
    {
        $s = $v->structure;
        $net = $v->score->net;
        $clamp = fn (float $x) => max(0.0, min(1.0, $x));
        $denom = max(1.0, $v->strikeStep * 2);

        $bullish = str_contains($s->classification, 'Bullish');
        $bearish = str_contains($s->classification, 'Bearish');
        $agreement = match (true) {
            $bullish && $net > 0  => 1.0,
            $bearish && $net < 0  => 1.0,
            ! $bullish && ! $bearish && abs($net) < 15 => 0.8,
            ($bullish && $net < 0) || ($bearish && $net > 0) => 0.2,
            default => 0.5,
        };

        $wall = $clamp((abs($s->callWall->shift ?? 0) + abs($s->putWall->shift ?? 0)) / $denom);
        $atm = $clamp(abs($s->atmShift ?? 0) / $denom);
        $pcr = match (true) {
            $s->pcrChange === null || $s->pcrChange == 0.0 => 0.5,
            ($s->pcrChange > 0) === ($net > 0)             => 1.0,
            default                                        => 0.2,
        };

        return (int) round(($agreement * 0.4 + $wall * 0.2 + $atm * 0.2 + $pcr * 0.2) * 100);
    }

    private function signed(?float $n): string
    {
        if ($n === null) {
            return '0';
        }

        return ($n > 0 ? '+' : '').rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    private function k(?float $strike): string
    {
        return $strike === null ? '—' : number_format($strike, 0);
    }

    private function oi(int $n): string
    {
        $a = abs($n);

        return match (true) {
            $a >= 1_000_000 => number_format($n / 1_000_000, 1).'M',
            $a >= 1_000     => number_format($n / 1_000, 0).'K',
            default         => (string) $n,
        };
    }

    private function lower(string $classification): string
    {
        return strtolower($classification);
    }
}
