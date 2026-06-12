<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\BullBearScore;
use App\Domain\MarketData\DTOs\ValidationOutcome;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;
use Illuminate\Support\Collection;

/**
 * Replay Validation (MD-3 Phase 4B/4C). Measures the realized forward move after a
 * signal (front-future price at the signal vs +30 min, close, and the favorable/adverse
 * excursions) and scores whether a directional read was predictive. Persisted data
 * only — a deterministic backtest. Shared by commentary accuracy + the pattern library.
 */
final class CommentaryValidation
{
    /** Move (%) within which a session is "flat" rather than a directional hit. */
    private const DEADBAND = 0.1;

    public function outcomeFor(OptionChainCommentarySnapshot $snap): ?ValidationOutcome
    {
        $cap = $snap->capture;
        if ($cap === null || $cap->future_ref === null || (float) $cap->future_ref <= 0) {
            return null;
        }

        $fwd = $this->forwardReturns($snap->instrument, $cap);
        $net = $snap->bull_score - $snap->bear_score;
        [, $label] = BullBearScore::verdict($net);
        $expectation = str_contains($label, 'Bullish') ? 'bull' : (str_contains($label, 'Bearish') ? 'bear' : 'neutral');

        return new ValidationOutcome(
            captureId: $cap->id,
            date: $cap->captured_at->timezone('Asia/Kolkata')->toDateString(),
            time: $cap->captured_at->timezone('Asia/Kolkata')->format('H:i'),
            headline: $snap->headline,
            confidence: $snap->confidence,
            bull: $snap->bull_score,
            bear: $snap->bear_score,
            net: $net,
            expectation: $expectation,
            priceAt: $fwd['priceAt'],
            ret30: $fwd['ret30'],
            retClose: $fwd['retClose'],
            result: $this->resultFor($expectation, $fwd['retClose']),
        );
    }

    /**
     * Forward returns from a signal capture: price at signal, +30 min, close, and the
     * favorable/adverse excursions (signed) over the rest of the session.
     *
     * @return array{priceAt: ?float, ret30: ?float, retClose: ?float, mfe: ?float, mae: ?float}
     */
    public function forwardReturns(string $instrument, OptionChainCapture $signal): array
    {
        $priceAt = (float) $signal->future_ref;
        $blank = ['priceAt' => $priceAt ?: null, 'ret30' => null, 'retClose' => null, 'mfe' => null, 'mae' => null];
        if ($priceAt <= 0) {
            return $blank;
        }

        $tradeDate = $signal->captured_at->timezone('Asia/Kolkata')->toDateString();
        $after = OptionChainCapture::where('underlying', $instrument)->where('source', 'kotak')
            ->whereDate('captured_at', $tradeDate)->where('captured_at', '>', $signal->captured_at)
            ->orderBy('captured_at')->get(['captured_at', 'future_ref'])
            ->filter(fn ($c) => $c->future_ref !== null)->values();

        if ($after->isEmpty()) {
            return $blank;
        }

        $ret = fn ($p) => round(((float) $p - $priceAt) / $priceAt * 100, 2);
        $cutoff = $signal->captured_at->copy()->addMinutes(30);
        $thirty = $after->first(fn ($c) => $c->captured_at->greaterThanOrEqualTo($cutoff));
        $prices = $after->pluck('future_ref')->map(fn ($p) => (float) $p);

        return [
            'priceAt' => $priceAt,
            'ret30' => $thirty ? $ret($thirty->future_ref) : null,
            'retClose' => $ret($after->last()->future_ref),
            'mfe' => $ret($prices->max()),
            'mae' => $ret($prices->min()),
        ];
    }

    /** Score a directional expectation against the close return. */
    public function resultFor(string $direction, ?float $retClose): string
    {
        if ($retClose === null) {
            return 'Pending';
        }

        return match ($direction) {
            'bull' => $retClose > self::DEADBAND ? 'Correct' : ($retClose < -self::DEADBAND ? 'Incorrect' : 'Flat'),
            'bear' => $retClose < -self::DEADBAND ? 'Correct' : ($retClose > self::DEADBAND ? 'Incorrect' : 'Flat'),
            default => '—',
        };
    }

    /**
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

    /** @param Collection<int, ValidationOutcome> $outcomes */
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
}
