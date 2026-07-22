<?php

namespace App\Domain\Analyst\Evidence\Warehouse;

use App\Domain\Analyst\Evidence\Contracts\EvidenceWarehouse;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use App\Domain\Analyst\Evidence\ValueObjects\SessionWindow;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the option-chain warehouse for one subject at one moment.
 *
 * HARD RULE: every query is bounded by `captured_at <= $asOf`. Nothing recorded after the moment
 * being compiled may enter a context — that is what lets Replay and Backtest use the same compiler
 * as the live card. This class never calls now().
 */
final class EloquentEvidenceWarehouse implements EvidenceWarehouse
{
    /** Sampled checkpoints across the session for the wall-leadership series. */
    private const CHECKPOINTS = 24;

    /** How far back the "since" comparison reaches for premium and OI change. */
    private const REFERENCE_MINUTES = 60;

    /** Prior expiry sessions consulted for the Time window comparison. */
    private const PRIOR_SESSIONS = 12;

    public function __construct(private readonly MarketSession $sessions) {}

    public function contextFor(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceContext
    {
        $date = $asOf->setTimezone('Asia/Kolkata')->toDateString();

        // Normalise at the boundary. captured_at is stored UTC, and Eloquent binds a Carbon using
        // its OWN timezone's wall clock — so an IST asOf silently compared 14:37 IST against
        // 14:37 UTC and read 5h30m into the future, past the close. A time-parameterised compiler
        // that leaks future data is worse than a broken one: replay and backtest look plausible
        // and are wrong.
        $asOf = $asOf->utc();

        $captures = $this->capturesUpTo($subject, $date, $asOf);

        if ($captures->isEmpty()) {
            return new EvidenceContext($subject, $asOf, SessionWindow::empty(), []);
        }

        $spotSeries = $captures->map(fn ($c) => [
            'at' => CarbonImmutable::parse($c->captured_at),
            'spot' => $c->future_ref !== null ? (float) $c->future_ref : null,
        ])->values()->all();

        $latest = $captures->last();
        $reference = $this->referenceCapture($captures, $asOf);
        $checkpoints = $this->sample($captures, self::CHECKPOINTS);

        $strikesByCapture = $this->strikesFor(
            array_unique(array_merge(
                [$latest->id, $reference?->id],
                array_column($checkpoints, 'id'),
            ))
        );

        $sessionKey = $this->sessionKeyFor($subject->underlying);

        return new EvidenceContext(
            subject: $subject,
            asOf: $asOf,
            window: new SessionWindow(
                spotSeries: $spotSeries,
                strikesNow: $strikesByCapture[$latest->id] ?? [],
                strikesThen: $reference !== null ? ($strikesByCapture[$reference->id] ?? []) : [],
                wallHistory: $this->wallHistory($checkpoints, $strikesByCapture),
                referenceAt: $reference !== null ? CarbonImmutable::parse($reference->captured_at) : null,
                sessionClose: $this->sessions->closeAt($sessionKey, $asOf),
                completeness: $this->completeness($captures, $sessionKey, $asOf),
            ),
            priorWindowTravel: $this->priorWindowTravel($subject, $asOf, $sessionKey),
        );
    }

    /** @return Collection<int, OptionChainCapture> */
    private function capturesUpTo(EvidenceSubject $subject, string $date, CarbonImmutable $asOf): Collection
    {
        return OptionChainCapture::query()
            ->where('underlying', $subject->underlying)
            ->whereDate('expiry_date', $subject->expiry->toDateString())
            ->whereDate('captured_at', $date)
            ->where('captured_at', '<=', $asOf)
            ->where('status', 'ok')
            ->orderBy('captured_at')
            ->get(['id', 'captured_at', 'future_ref', 'atm_strike']);
    }

    /** The capture nearest to one reference-window back — what "since 1:45" points at. */
    private function referenceCapture(Collection $captures, CarbonImmutable $asOf): ?OptionChainCapture
    {
        $target = $asOf->subMinutes(self::REFERENCE_MINUTES);

        $earlier = $captures->filter(fn ($c) => CarbonImmutable::parse($c->captured_at)->lessThanOrEqualTo($target));

        return $earlier->isNotEmpty() ? $earlier->last() : $captures->first();
    }

    /** @return list<array{id: int, at: CarbonImmutable, spot: float|null}> */
    private function sample(Collection $captures, int $limit): array
    {
        $total = $captures->count();
        if ($total === 0) {
            return [];
        }

        $step = max(1, (int) ceil($total / $limit));

        $out = [];
        foreach ($captures->values() as $i => $capture) {
            if ($i % $step === 0 || $i === $total - 1) {
                $out[] = [
                    'id' => $capture->id,
                    'at' => CarbonImmutable::parse($capture->captured_at),
                    'spot' => $capture->future_ref !== null ? (float) $capture->future_ref : null,
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $captureIds
     * @return array<int, array<string, array{ce_oi: int, ce_ltp: float|null, pe_oi: int, pe_ltp: float|null}>>
     */
    private function strikesFor(array $captureIds): array
    {
        $ids = array_values(array_filter($captureIds));
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('option_chain_strikes')
            ->whereIn('capture_id', $ids)
            ->get(['capture_id', 'strike', 'ce_oi', 'ce_ltp', 'pe_oi', 'pe_ltp']);

        $out = [];
        foreach ($rows as $row) {
            $key = rtrim(rtrim(number_format((float) $row->strike, 2, '.', ''), '0'), '.');
            $out[$row->capture_id][$key] = [
                'ce_oi' => (int) $row->ce_oi,
                'ce_ltp' => $row->ce_ltp !== null ? (float) $row->ce_ltp : null,
                'pe_oi' => (int) $row->pe_oi,
                'pe_ltp' => $row->pe_ltp !== null ? (float) $row->pe_ltp : null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{id: int, at: CarbonImmutable, spot: float|null}>  $checkpoints
     * @return list<array{at: CarbonImmutable, call: float|null, put: float|null, spot: float|null}>
     */
    private function wallHistory(array $checkpoints, array $strikesByCapture): array
    {
        $out = [];
        foreach ($checkpoints as $checkpoint) {
            $strikes = $strikesByCapture[$checkpoint['id']] ?? [];
            $out[] = [
                'at' => $checkpoint['at'],
                'call' => $this->leader($strikes, 'ce_oi'),
                'put' => $this->leader($strikes, 'pe_oi'),
                'spot' => $checkpoint['spot'],
            ];
        }

        return $out;
    }

    private function leader(array $strikes, string $field): ?float
    {
        $best = null;
        $bestOi = 0;
        foreach ($strikes as $key => $data) {
            $oi = (int) ($data[$field] ?? 0);
            if ($oi > $bestOi) {
                $bestOi = $oi;
                $best = (float) $key;
            }
        }

        return $best;
    }

    /**
     * How much the same clock window travelled on prior sessions that were themselves expiry days —
     * the only honest comparison for "what does this window normally do".
     *
     * @return list<float>
     */
    private function priorWindowTravel(EvidenceSubject $subject, CarbonImmutable $asOf, string $sessionKey): array
    {
        $ist = $asOf->setTimezone('Asia/Kolkata');
        $fromClock = $ist->format('H:i:s');

        $dates = OptionChainCapture::query()
            ->where('underlying', $subject->underlying)
            ->whereColumn('expiry_date', '=', DB::raw('DATE(captured_at)'))
            ->whereDate('captured_at', '<', $ist->toDateString())
            ->select(DB::raw('DATE(captured_at) as d'))
            ->distinct()
            ->orderByDesc('d')
            ->limit(self::PRIOR_SESSIONS)
            ->pluck('d');

        $travel = [];
        foreach ($dates as $date) {
            $range = OptionChainCapture::query()
                ->where('underlying', $subject->underlying)
                ->whereDate('captured_at', $date)
                ->whereRaw('TIME(captured_at) >= ?', [$fromClock])
                ->whereNotNull('future_ref')
                ->selectRaw('MAX(future_ref) - MIN(future_ref) as travel')
                ->value('travel');

            if ($range !== null) {
                $travel[] = (float) $range;
            }
        }

        return $travel;
    }

    private function completeness(Collection $captures, string $sessionKey, CarbonImmutable $asOf): DataCompleteness
    {
        $observed = $captures->count();
        $expected = $this->sessions->expectedElapsedMinutes($sessionKey, $asOf) ?? $observed;

        $gaps = [];
        $previous = null;
        foreach ($captures as $capture) {
            $at = CarbonImmutable::parse($capture->captured_at);
            if ($previous !== null && $previous->diffInMinutes($at) > 5) {
                $gaps[] = $previous->setTimezone('Asia/Kolkata')->format('g:i')
                    .'–'.$at->setTimezone('Asia/Kolkata')->format('g:i');
            }
            $previous = $at;
        }

        return new DataCompleteness($observed, max($observed, (int) $expected), $gaps);
    }

    private function sessionKeyFor(string $underlying): string
    {
        foreach (config('marketdata.capture.underlyings', []) as $u) {
            if (($u['name'] ?? null) === $underlying) {
                return $u['session'] ?? 'nse';
            }
        }

        return 'nse';
    }
}
