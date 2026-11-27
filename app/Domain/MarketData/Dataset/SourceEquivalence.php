<?php

namespace App\Domain\MarketData\Dataset;

use Illuminate\Support\Facades\DB;

/**
 * Is a broker proven to give the SAME values as the primary for a data type in a market (doc 18 R3)? Proven = on each
 * of the last N reconciled sessions, at least M values were compared and EVERY one was identical on EVERY field.
 * Derived on read from feed_reconciliation (no second table to drift); one bad session un-proves it at once.
 */
final class SourceEquivalence
{
    public function proven(string $dataType, string $market, string $provider): bool
    {
        return $this->status($dataType, $market, $provider)['proven'];
    }

    /** @return array{proven: bool, sessions: int, need: int, why: string} */
    public function status(string $dataType, string $market, string $provider): array
    {
        $need = max(1, (int) config('marketdata.dataset.equivalence_sessions', 5));
        $min = (int) config('marketdata.dataset.equivalence_min_compared', 30);
        $days = DB::table('feed_reconciliation')->where('data_type', $dataType)->where('market', $market)
            ->where('provider', $provider)->whereColumn('provider', '!=', 'primary_provider')
            ->orderByDesc('trade_date')->get(['trade_date', 'identical'])->groupBy('trade_date')->take($need);
        $good = 0;
        foreach ($days as $date => $rows) {
            $n = 0;
            foreach ($rows as $r) {
                $id = (array) json_decode((string) $r->identical, true);
                $total = (int) ($id['n'] ?? 0);
                unset($id['n']);
                foreach ($id as $field => $equal) {
                    if ((int) $equal !== $total) {
                        return ['proven' => false, 'sessions' => $good, 'need' => $need,
                            'why' => "{$date}: {$field} differs on ".($total - (int) $equal)." of {$total}"];
                    }
                }
                $n += $total;
            }
            if ($n < $min) {
                return ['proven' => false, 'sessions' => $good, 'need' => $need, 'why' => "{$date}: only {$n} values compared"];
            }
            $good++;
        }

        return ['proven' => $good >= $need, 'sessions' => $good, 'need' => $need,
            'why' => $good >= $need ? 'identical every session' : "{$good} of {$need} sessions so far"];
    }
}
