<?php

namespace App\Domain\Account\Services;

use App\Domain\Account\DTOs\AccountStatement;
use App\Domain\Account\DTOs\CurvePoint;
use App\Domain\Account\DTOs\StatementMonth;
use Carbon\CarbonImmutable;

/**
 * The account in a few facts, for TradeGenome Lens ("what is my account saying?", doc 97): per account its balance,
 * the trading result today / this week / this month (fees and funding split out), and how far the trading result is
 * below its best point so far. Deposits and withdrawals never count as result: the result to a day is the balance
 * minus what was brought in net. Built from AccountStatementBuilder; read-only; bcmath, truncating.
 */
final class AccountGlance
{
    public function __construct(private readonly AccountStatementBuilder $statements) {}

    /** @return list<array<string, mixed>> */
    public function build(int $userId, string $tz, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        $out = [];
        foreach ($this->statements->accounts($userId) as $a) {
            $s = $this->statements->forAccount($userId, $a->id, $tz, $now);
            if ($s !== null) {
                $out[] = $this->one($s, $now);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function one(AccountStatement $s, CarbonImmutable $now): array
    {
        $month = $this->month($s->months, $now->format('Y-m'));
        $split = $month?->split;

        return [
            'name' => $s->name,
            'currency' => $s->currency,
            'manual' => $s->manual,
            'since' => $s->since?->toDateString(),
            'balance' => $s->summary->balance,
            'brought_in' => $s->summary->broughtIn,
            'taken_out' => $s->summary->takenOut,
            'result_total' => $s->summary->result,
            'result_today' => $this->resultSince($s->curve, $now->subDay()->toDateString()),
            'result_week' => $this->resultSince($s->curve, $now->startOfWeek()->subDay()->toDateString()),
            'month' => $month === null ? null : [
                'label' => $month->label,
                'opening' => $month->opening,
                'brought_in' => $month->broughtIn,
                'taken_out' => $month->takenOut,
                'result' => $month->result,
                'result_pct' => $month->resultPct,
                'pnl' => $split?->pnl,
                'fees' => $split?->fees,
                'funding' => $split?->funding,
                'fills' => $split?->fills,
            ],
            'from_peak' => $this->fromPeak($s->curve),
            'month_deepest_drop' => $this->deepestDrop($s->curve, $now->startOfMonth()->subDay()->toDateString()),
        ];
    }

    /** @param list<StatementMonth> $months */
    private function month(array $months, string $ym): ?StatementMonth
    {
        foreach ($months as $m) {
            if ($m->month === $ym) {
                return $m;
            }
        }

        return null;
    }

    private function resultOf(CurvePoint $p): string
    {
        return bcsub($p->balance, $p->broughtIn, 8);
    }

    /**
     * The trading result after the end of $day up to the last curve point; null when the curve does not reach back
     * to $day (the account is younger: then everything is "since").
     *
     * @param  list<CurvePoint>  $curve
     */
    private function resultSince(array $curve, string $day): ?string
    {
        if ($curve === []) {
            return null;
        }
        $base = null;
        foreach ($curve as $p) {
            if ($p->date <= $day) {
                $base = $p;
            }
        }
        $last = $curve[array_key_last($curve)];

        return $base === null ? null : $this->trim(bcsub($this->resultOf($last), $this->resultOf($base), 8));
    }

    /**
     * How far the trading result now is below its best day so far (0 at a new high; never positive), and the date of
     * that best day.
     *
     * @param  list<CurvePoint>  $curve
     * @return array{amount: string, peak_date: string}|null
     */
    private function fromPeak(array $curve): ?array
    {
        if ($curve === []) {
            return null;
        }
        $peak = null;
        $peakDate = null;
        foreach ($curve as $p) {
            $r = $this->resultOf($p);
            if ($peak === null || bccomp($r, $peak, 8) > 0) {
                $peak = $r;
                $peakDate = $p->date;
            }
        }
        $now = $this->resultOf($curve[array_key_last($curve)]);

        return ['amount' => $this->trim(bcsub($now, $peak, 8)), 'peak_date' => $peakDate];
    }

    /**
     * The deepest fall of the trading result below its running best, counted from the end of $before (the day before
     * the month starts) to now: 0 when it never fell; never positive. Null when the curve does not reach $before.
     *
     * @param  list<CurvePoint>  $curve
     */
    private function deepestDrop(array $curve, string $before): ?string
    {
        $start = null;
        $points = [];
        foreach ($curve as $p) {
            if ($p->date <= $before) {
                $start = $p;
            } else {
                $points[] = $p;
            }
        }
        if ($start === null) {
            return null;
        }
        $best = $this->resultOf($start);
        $deepest = '0';
        foreach ($points as $p) {
            $r = $this->resultOf($p);
            if (bccomp($r, $best, 8) > 0) {
                $best = $r;
            }
            $drop = bcsub($r, $best, 8);
            if (bccomp($drop, $deepest, 8) < 0) {
                $deepest = $drop;
            }
        }

        return $this->trim($deepest);
    }

    private function trim(string $v): string
    {
        return bcadd($v, '0', 2);
    }
}
