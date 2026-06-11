<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\BullBearScore;
use App\Domain\MarketData\DTOs\ValidationOutcome;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Replay Validation (MD-3 Phase 4B). For each stored commentary snapshot, measures the
 * realized forward return (front-future price at the signal vs +30 min and the close)
 * and scores whether the bull/bear read was predictive. Persisted data only — the
 * outcome is a deterministic backtest of historical signals.
 */
final class CommentaryValidation
{
    /** Move (fraction) within which a session is "flat" rather than a directional hit. */
    private const DEADBAND = 0.001; // 0.1%

    public function outcomeFor(OptionChainCommentarySnapshot $snap): ?ValidationOutcome
    {
        $cap = $snap->capture;
        if ($cap === null || $cap->future_ref === null) {
            return null;
        }

        $priceAt = (float) $cap->future_ref;
        if ($priceAt <= 0) {
            return null;
        }

        $tradeDate = $cap->captured_at->timezone('Asia/Kolkata')->toDateString();
        $price30 = $this->priceAtOrAfter($snap->instrument, $tradeDate, $cap->captured_at->addMinutes(30));
        $priceClose = $this->closingPrice($snap->instrument, $tradeDate);

        $ret30 = $price30 !== null ? round(($price30 - $priceAt) / $priceAt * 100, 2) : null;
        $retClose = $priceClose !== null ? round(($priceClose - $priceAt) / $priceAt * 100, 2) : null;

        $net = $snap->bull_score - $snap->bear_score;
        [, $label] = BullBearScore::verdict($net);
        $expectation = str_contains($label, 'Bullish') ? 'bull' : (str_contains($label, 'Bearish') ? 'bear' : 'neutral');

        return new ValidationOutcome(
            captureId: $cap->id,
            date: $tradeDate,
            time: $cap->captured_at->timezone('Asia/Kolkata')->format('H:i'),
            headline: $snap->headline,
            confidence: $snap->confidence,
            bull: $snap->bull_score,
            bear: $snap->bear_score,
            net: $net,
            expectation: $expectation,
            priceAt: $priceAt,
            ret30: $ret30,
            retClose: $retClose,
            result: $this->result($expectation, $retClose),
        );
    }

    /**
     * Validated outcomes for an instrument over a date range, newest first.
     *
     * @return Collection<int, ValidationOutcome>
     */
    public function series(string $instrument, ?string $from = null, ?string $to = null): Collection
    {
        return OptionChainCommentarySnapshot::with('capture')
            ->where('instrument', $instrument)
            ->when($from, fn ($q) => $q->whereDate('trade_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('trade_date', '<=', $to))
            ->orderByDesc('capture_id')->get()
            ->map(fn ($snap) => $this->outcomeFor($snap))
            ->filter()
            ->values();
    }

    /**
     * Accuracy aggregates over a set of outcomes.
     *
     * @param  Collection<int, ValidationOutcome>  $outcomes
     */
    public function accuracy(Collection $outcomes): array
    {
        $scored = $outcomes->filter(fn ($o) => $o->scored());
        $correct = $scored->where('result', 'Correct')->count();
        $highConf = $scored->filter(fn ($o) => $o->confidence >= 70);

        return [
            'total' => $outcomes->count(),
            'scored' => $scored->count(),
            'correct' => $correct,
            'accuracy' => $scored->count() ? (int) round($correct / $scored->count() * 100) : null,
            'highConfAccuracy' => $highConf->count()
                ? (int) round($highConf->where('result', 'Correct')->count() / $highConf->count() * 100)
                : null,
        ];
    }

    private function result(string $expectation, ?float $retClose): string
    {
        if ($retClose === null) {
            return 'Pending';
        }
        $band = self::DEADBAND * 100;

        return match ($expectation) {
            'bull' => $retClose > $band ? 'Correct' : ($retClose < -$band ? 'Incorrect' : 'Flat'),
            'bear' => $retClose < -$band ? 'Correct' : ($retClose > $band ? 'Incorrect' : 'Flat'),
            default => '—', // neutral calls aren't scored directionally
        };
    }

    private function priceAtOrAfter(string $instrument, string $tradeDate, \Carbon\CarbonInterface $at): ?float
    {
        $ref = OptionChainCapture::where('underlying', $instrument)->where('source', 'kotak')
            ->whereDate('captured_at', $tradeDate)->where('captured_at', '>=', $at)
            ->orderBy('captured_at')->value('future_ref');

        return $ref !== null ? (float) $ref : null;
    }

    private function closingPrice(string $instrument, string $tradeDate): ?float
    {
        $ref = OptionChainCapture::where('underlying', $instrument)->where('source', 'kotak')
            ->whereDate('captured_at', $tradeDate)->latest('captured_at')->value('future_ref');

        return $ref !== null ? (float) $ref : null;
    }
}
