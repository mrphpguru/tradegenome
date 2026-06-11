<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;

/**
 * Records the immutable daily baseline from the first OK capture of a session (MD-3).
 * firstOrCreate keeps it immutable — once a day's baseline exists, later captures
 * never change it, so migration analysis is stable even if an intraday capture fails.
 */
final class DailyBaselineRecorder
{
    public function ensure(OptionChainCapture $capture): ?OptionChainDailyBaseline
    {
        if ($capture->status !== 'ok') {
            return null;
        }

        $tradeDate = $capture->captured_at->timezone('Asia/Kolkata')->toDateString();

        // Immutable: keep the first baseline. whereDate (not firstOrCreate) because the
        // date cast stores 00:00:00, which an exact where() match would miss.
        $existing = OptionChainDailyBaseline::query()
            ->where('instrument', $capture->underlying)
            ->whereDate('trade_date', $tradeDate)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        return OptionChainDailyBaseline::create([
            'instrument' => $capture->underlying,
            'trade_date' => $tradeDate,
            'capture_id' => $capture->id,
            'opening_spot' => $capture->future_ref,
            'opening_atm' => $capture->atm_strike,
            'opening_pcr' => $this->openingPcr($capture),
            'captured_at' => $capture->captured_at,
        ]);
    }

    private function openingPcr(OptionChainCapture $capture): ?float
    {
        $pe = (int) $capture->strikes->sum('pe_oi');
        $ce = (int) $capture->strikes->sum('ce_oi');

        return ChainMath::pcr($pe, $ce);
    }
}
