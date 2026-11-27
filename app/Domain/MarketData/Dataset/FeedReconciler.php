<?php

namespace App\Domain\MarketData\Dataset;

use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Doc 18 R0: for one trading day, how complete each broker was and how often its value was IDENTICAL to the primary's,
 * field by field — bars (instrument_bars_raw), option chains (per strike, same minute), futures quotes (same minute) and
 * the exchange referee (each source's last chain of the day vs the bhavcopy's OI). Rows go to feed_reconciliation;
 * SourceEquivalence reads them. Read-only on the market data itself.
 */
final class FeedReconciler
{
    private const BAR_FIELDS = ['open', 'high', 'low', 'close', 'volume'];

    private const CHAIN_FIELDS = ['ce_ltp', 'ce_oi', 'ce_volume', 'pe_ltp', 'pe_oi', 'pe_volume', 'ce_bid', 'ce_ask', 'pe_bid', 'pe_ask'];

    private const QUOTE_FIELDS = ['ltp', 'open_interest', 'volume', 'lower_circuit', 'upper_circuit', 'bid', 'ask', 'bid_qty', 'ask_qty'];

    public function __construct(private readonly MarketSession $session, private readonly PrimarySource $primary) {}

    /** @return list<array<string, mixed>> the rows written */
    public function reconcile(CarbonImmutable $day): array
    {
        $date = $day->setTimezone('Asia/Kolkata')->toDateString();
        [$from, $to] = $this->utcDay($date);
        $rows = array_merge($this->bars($date, $from, $to), $this->chains($date, $from, $to), $this->quotes($date, $from, $to));
        foreach ($rows as $r) {
            DB::table('feed_reconciliation')->updateOrInsert(
                ['trade_date' => $date, 'data_type' => $r['data_type'], 'scope' => $r['scope'], 'provider' => $r['provider']],
                ['market' => $r['market'], 'primary_provider' => $r['primary_provider'], 'expected' => $r['expected'],
                    'have' => $r['have'], 'compared' => $r['compared'], 'identical' => json_encode($r['identical']),
                    'rule_version' => (string) config('marketdata.dataset.rule_version', 'ds-1'),
                    'created_at' => now(), 'updated_at' => now()],
            );
        }

        return $rows;
    }

    private function bars(string $date, string $from, string $to): array
    {
        $primary = $this->primary->bars();
        $out = [];
        $series = DB::table('instrument_bars_raw as r')->join('instruments as i', 'i.id', '=', 'r.instrument_id')
            ->whereBetween('r.ts_utc', [$from, $to])->where('r.granularity', 'm1')
            ->whereRaw(self::traded('r', 'i'))
            ->groupBy('r.instrument_id', 'i.canonical_key', 'r.provider')
            ->selectRaw('r.instrument_id, i.canonical_key, r.provider, count(*) n')->get()->groupBy('instrument_id');
        foreach ($series as $id => $byProvider) {
            $key = (string) $byProvider->first()->canonical_key;
            $union = DB::table('instrument_bars_raw as r')->join('instruments as i', 'i.id', '=', 'r.instrument_id')
                ->where('r.instrument_id', $id)->where('r.granularity', 'm1')->whereBetween('r.ts_utc', [$from, $to])
                ->whereRaw(self::traded('r', 'i'))->distinct()->count('r.ts_utc');
            foreach ($byProvider as $p) {
                $cmp = $p->provider === $primary ? null : $this->compare(
                    'instrument_bars_raw as a', 'instrument_bars_raw as b',
                    fn ($q) => $q->on('b.instrument_id', '=', 'a.instrument_id')->on('b.granularity', '=', 'a.granularity')->on('b.ts_utc', '=', 'a.ts_utc'),
                    fn ($q) => $q->where('a.instrument_id', $id)->where('a.granularity', 'm1')->where('a.provider', $primary)
                        ->where('b.provider', $p->provider)->whereBetween('a.ts_utc', [$from, $to]),
                    self::BAR_FIELDS);
                $out[] = $this->row('bars', $key, $this->market($key), $p->provider, $primary, $union, (int) $p->n, $cmp);
            }
        }

        return $out;
    }

    /**
     * A minute that TRADED. Fyers sends a bar for every minute, a no-trade minute as a flat bar with volume 0; SmartAPI
     * leaves such minutes out (26 Nov 2026: 848 of 849 Fyers-only crude Feb minutes were exactly that). A no-trade minute
     * is not data either broker is missing. Indices carry no volume, so every index minute counts.
     */
    public static function traded(string $bar, string $instrument): string
    {
        return "({$instrument}.kind = 'index' or not (coalesce({$bar}.volume, 0) = 0 and {$bar}.open = {$bar}.close and {$bar}.high = {$bar}.low and {$bar}.open = {$bar}.high))";
    }

    private function chains(string $date, string $from, string $to): array
    {
        $out = [];
        // main boards (one per minute) + spare boards (doc 18 R2: a second broker beside the main one)
        $count = fn (string $table) => DB::table($table)->whereBetween('captured_at', [$from, $to])->where('source', '!=', 'bhavcopy')
            ->groupBy('underlying', 'exchange', 'expiry_date', 'source')
            ->selectRaw('underlying, exchange, expiry_date, source, count(*) n')->get();
        $series = $count('option_chain_captures')->concat($count('option_chain_spare_captures'))
            ->groupBy(fn ($r) => $r->underlying.'|'.substr((string) $r->expiry_date, 0, 10));
        foreach ($series as $k => $rows) {
            [$underlying, $expiry] = explode('|', $k);
            $exchange = (string) $rows->first()->exchange;
            $market = $this->marketOf($exchange);
            $primary = $this->primary->chains($underlying);
            $minutes = fn (string $table) => DB::table($table)->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
                ->where('source', '!=', 'bhavcopy')->whereBetween('captured_at', [$from, $to])->distinct()->pluck('captured_at');
            $union = $minutes('option_chain_captures')->concat($minutes('option_chain_spare_captures'))->unique()->count();
            $expected = max($union, $this->sessionMinutes($exchange, $date));
            foreach ($rows->groupBy('source') as $source => $bySource) {
                $cmp = null;
                if ($source !== $primary) {
                    $cmp = $this->compare('option_chain_captures as ca', 'option_chain_spare_captures as cb',
                        fn ($q) => $q->on('cb.underlying', '=', 'ca.underlying')->on('cb.expiry_date', '=', 'ca.expiry_date')->on('cb.captured_at', '=', 'ca.captured_at'),
                        fn ($q) => $q->where('ca.underlying', $underlying)->whereDate('ca.expiry_date', $expiry)->where('ca.source', $primary)
                            ->where('cb.source', $source)->whereBetween('ca.captured_at', [$from, $to]),
                        self::CHAIN_FIELDS, strikes: ['option_chain_strikes', 'option_chain_spare_strikes']);
                }
                $out[] = $this->row('chains', "{$underlying}:{$expiry}", $market, (string) $source, $primary, $expected, (int) $bySource->sum('n'), $cmp);
            }
            // the exchange referee: each source's last board of the day vs the bhavcopy's final OI
            $bhav = DB::table('option_chain_captures')->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
                ->where('source', 'bhavcopy')->whereBetween('captured_at', [$from, $to])->value('id');
            if ($bhav === null) {
                continue;
            }
            foreach ($rows->pluck('source')->unique() as $source) {
                [$last, $strikes] = $this->lastBoard($underlying, $expiry, (string) $source, $from, $to);
                $n = DB::table('option_chain_strikes as a')->join("{$strikes} as b", fn ($j) => $j->on('b.strike', '=', 'a.strike'))
                    ->where('a.capture_id', $bhav)->where('b.capture_id', $last)
                    ->selectRaw('count(*) n, '.$this->sums(['ce_oi', 'pe_oi']))->first();
                $out[] = $this->row('chains_eod', "{$underlying}:{$expiry}", $market, (string) $source, 'bhavcopy',
                    (int) $n->n, (int) $n->n, ['compared' => (int) $n->n,
                        'identical' => ['n' => (int) $n->n, 'ce_oi' => (int) $n->ce_oi, 'pe_oi' => (int) $n->pe_oi]]);
            }
        }

        return $out;
    }

    /** @return array{0: ?int, 1: string} the source's last board of the day and its strikes table */
    private function lastBoard(string $underlying, string $expiry, string $source, string $from, string $to): array
    {
        $last = fn (string $t) => DB::table($t)->where('underlying', $underlying)->whereDate('expiry_date', $expiry)
            ->where('source', $source)->whereBetween('captured_at', [$from, $to])->orderByDesc('captured_at')->first(['id', 'captured_at']);
        $main = $last('option_chain_captures');
        $spare = $last('option_chain_spare_captures');

        return ($spare !== null && ($main === null || $spare->captured_at > $main->captured_at))
            ? [$spare->id, 'option_chain_spare_strikes'] : [$main?->id, 'option_chain_strikes'];
    }

    private function quotes(string $date, string $from, string $to): array
    {
        $primary = $this->primary->quotes();
        $out = [];
        $series = DB::table('instrument_quotes as q')->join('instruments as i', 'i.id', '=', 'q.instrument_id')
            ->whereBetween('q.ts_utc', [$from, $to])->groupBy('q.instrument_id', 'i.canonical_key', 'q.provider')
            ->selectRaw('q.instrument_id, i.canonical_key, q.provider, count(*) n')->get()->groupBy('instrument_id');
        foreach ($series as $id => $byProvider) {
            $key = (string) $byProvider->first()->canonical_key;
            $union = DB::table('instrument_quotes')->where('instrument_id', $id)->whereBetween('ts_utc', [$from, $to])->distinct()->count('ts_utc');
            foreach ($byProvider as $p) {
                $cmp = $p->provider === $primary ? null : $this->compare('instrument_quotes as a', 'instrument_quotes as b',
                    fn ($q) => $q->on('b.instrument_id', '=', 'a.instrument_id')->on('b.ts_utc', '=', 'a.ts_utc'),
                    fn ($q) => $q->where('a.instrument_id', $id)->where('a.provider', $primary)->where('b.provider', $p->provider)
                        ->whereBetween('a.ts_utc', [$from, $to]),
                    self::QUOTE_FIELDS);
                $out[] = $this->row('quotes', $key, $this->market($key), $p->provider, $primary, $union, (int) $p->n, $cmp);
            }
        }

        return $out;
    }

    /**
     * Same-minute comparison of the primary (alias a / ca) with another source (b / cb): how many minutes both have and,
     * per field, how many values are exactly equal (both empty counts as equal). Chains compare strike by strike.
     *
     * @param  list<string>  $fields
     * @return array{compared: int, identical: array<string, int>}
     */
    private function compare(string $left, string $right, callable $on, callable $where, array $fields, ?array $strikes = null): array
    {
        $q = DB::table($left)->join($right, $on);
        $where($q);
        if ($strikes === null) {
            $r = $q->selectRaw('count(*) n, '.$this->sums($fields))->first();

            return ['compared' => (int) $r->n, 'identical' => ['n' => (int) $r->n] + $this->counts($r, $fields)];
        }
        $minutes = (clone $q)->count();
        $q->join("{$strikes[0]} as a", 'a.capture_id', '=', 'ca.id')
            ->join("{$strikes[1]} as b", fn ($j) => $j->on('b.capture_id', '=', 'cb.id')->on('b.strike', '=', 'a.strike'));
        $r = $q->selectRaw('count(*) n, '.$this->sums($fields))->first();

        return ['compared' => $minutes, 'identical' => ['n' => (int) $r->n] + $this->counts($r, $fields)];
    }

    private function sums(array $fields): string
    {
        return implode(', ', array_map(fn ($f) => "sum(case when a.{$f} = b.{$f} or (a.{$f} is null and b.{$f} is null) then 1 else 0 end) {$f}", $fields));
    }

    private function counts(object $r, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $out[$f] = (int) ($r->{$f} ?? 0);
        }

        return $out;
    }

    private function row(string $type, string $scope, string $market, string $provider, string $primary, int $expected, int $have, ?array $cmp): array
    {
        return ['data_type' => $type, 'scope' => $scope, 'market' => $market, 'provider' => $provider, 'primary_provider' => $primary,
            'expected' => $expected, 'have' => $have, 'compared' => $cmp['compared'] ?? $have,
            'identical' => $cmp['identical'] ?? ['n' => $have]];
    }

    private function market(string $canonicalKey): string
    {
        return strtoupper(explode(':', $canonicalKey)[0] ?? '');
    }

    private function marketOf(string $exchange): string
    {
        return match (strtolower($exchange)) {
            'mcx_fo' => 'MCX', 'bse_fo' => 'BSE', default => 'NSE',
        };
    }

    private function sessionMinutes(string $exchange, string $date): int
    {
        $key = $this->session->sessionKeyForSegment(strtoupper($exchange));
        $m = $key !== null ? $this->session->sessionMinutes($key, CarbonImmutable::parse($date.' 12:00', 'Asia/Kolkata')) : null;

        return $m !== null ? $m + 1 : 0;
    }

    /** @return array{0: string, 1: string} the IST trading day as a UTC range */
    private function utcDay(string $date): array
    {
        $d = CarbonImmutable::parse($date, 'Asia/Kolkata');

        return [$d->startOfDay()->utc()->format('Y-m-d H:i:s'), $d->endOfDay()->utc()->format('Y-m-d H:i:s')];
    }
}
