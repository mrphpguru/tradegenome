<?php

namespace App\Domain\MarketData\Dataset;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The ONE series a backtest reads (doc 18 R4): per trading day the primary broker's values; a minute the primary lacks
 * is taken from another broker ONLY if that broker is proven equivalent for that data type and market (marked); else it
 * is a hole, reported, never guessed. A chain minute is always one whole capture (one broker, one instant), so every leg
 * of a straddle / strangle / spread is priced from the same snapshot.
 */
final class ResearchSeries
{
    public function __construct(private readonly PrimarySource $primary, private readonly SourceEquivalence $equivalence) {}

    /**
     * @return array{bars: list<array<string, mixed>>, holes: list<string>, sources: array<string, int>, rule: string}
     */
    public function bars(int $instrumentId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $key = (string) DB::table('instruments')->where('id', $instrumentId)->value('canonical_key');
        $market = strtoupper(explode(':', $key)[0] ?? '');
        $primary = $this->primary->bars();
        // no-trade minutes (a broker's flat zero-volume placeholder) are not data and not holes: left out
        $rows = DB::table('instrument_bars_raw as r')->join('instruments as i', 'i.id', '=', 'r.instrument_id')
            ->where('r.instrument_id', $instrumentId)->where('r.granularity', 'm1')
            ->whereBetween('r.ts_utc', [$from->utc()->format('Y-m-d H:i:s'), $to->utc()->format('Y-m-d H:i:s')])
            ->whereRaw(FeedReconciler::traded('r', 'i'))->orderBy('r.ts_utc')->get(['r.*'])->groupBy('ts_utc');
        $allowed = fn (string $p) => $p === $primary || $this->equivalence->proven('bars', $market, $p);
        $bars = [];
        $holes = [];
        $sources = [];
        foreach ($rows as $ts => $byProvider) {
            $pick = $byProvider->firstWhere('provider', $primary)
                ?? $byProvider->first(fn ($r) => $allowed((string) $r->provider));
            if ($pick === null) {
                $holes[] = (string) $ts;   // only an unproven broker has this minute

                continue;
            }
            $sources[$pick->provider] = ($sources[$pick->provider] ?? 0) + 1;
            $bars[] = ['ts_utc' => (string) $ts, 'open' => (float) $pick->open, 'high' => (float) $pick->high, 'low' => (float) $pick->low,
                'close' => (float) $pick->close, 'volume' => $pick->volume !== null ? (float) $pick->volume : null, 'source' => $pick->provider];
        }

        return ['bars' => $bars, 'holes' => $holes, 'sources' => $sources, 'rule' => $this->rule()];
    }

    /**
     * The chain for one minute, whole, from one broker: the primary's capture, else a proven-equivalent broker's.
     *
     * @return array{capture_id: ?int, source: ?string, strikes: list<object>, rule: string}
     */
    public function chainAt(string $underlying, string $expiry, CarbonImmutable $minute): array
    {
        $at = $minute->utc()->startOfMinute()->format('Y-m-d H:i:s');
        $captures = DB::table('option_chain_captures')->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
            ->where('captured_at', $at)->where('source', '!=', 'bhavcopy')->get(['id', 'source', 'exchange']);
        $primary = $this->primary->chains($underlying);
        $pick = $captures->firstWhere('source', $primary);
        if ($pick === null) {
            $market = match ((string) ($captures->first()->exchange ?? '')) {
                'mcx_fo' => 'MCX', 'bse_fo' => 'BSE', default => 'NSE'
            };
            $pick = $captures->first(fn ($c) => $this->equivalence->proven('chains', $market, (string) $c->source));
        }

        return ['capture_id' => $pick?->id, 'source' => $pick?->source, 'rule' => $this->rule(),
            'strikes' => $pick === null ? [] : DB::table('option_chain_strikes')->where('capture_id', $pick->id)->orderBy('strike')->get()->all()];
    }

    /**
     * Coverage of a chain series per day: what a backtest over these days can and cannot price.
     *
     * @return list<array{date: string, primary: int, stand_in: int, missing: int, primary_source: string}>
     */
    public function chainCoverage(string $underlying, string $expiry, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $primary = $this->primary->chains($underlying);
        $rows = DB::table('option_chain_captures')->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
            ->where('source', '!=', 'bhavcopy')
            ->whereBetween('captured_at', [$from->utc()->format('Y-m-d H:i:s'), $to->utc()->format('Y-m-d H:i:s')])
            ->get(['captured_at', 'source', 'exchange'])->groupBy(fn ($r) => CarbonImmutable::parse($r->captured_at, 'UTC')->setTimezone('Asia/Kolkata')->toDateString());
        $out = [];
        foreach ($rows as $date => $day) {
            $market = match ((string) $day->first()->exchange) {
                'mcx_fo' => 'MCX', 'bse_fo' => 'BSE', default => 'NSE'
            };
            $byMinute = $day->groupBy('captured_at');
            $p = $s = $m = 0;
            foreach ($byMinute as $caps) {
                if ($caps->contains('source', $primary)) {
                    $p++;
                } elseif ($caps->contains(fn ($c) => $this->equivalence->proven('chains', $market, (string) $c->source))) {
                    $s++;
                } else {
                    $m++;
                }
            }
            $out[] = ['date' => $date, 'primary' => $p, 'stand_in' => $s, 'missing' => $m, 'primary_source' => $primary];
        }

        return $out;
    }

    private function rule(): string
    {
        return (string) config('marketdata.dataset.rule_version', 'ds-1');
    }
}
