<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Sessions\SessionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the trading calendar current (owner 24 Nov 2026: "if the calendar is not updated, the feed work must update
 * it"). The calendar treats a missing day inside its observed range as "no trading", so it must never have gaps:
 *
 *   FILL   every day after the last calendar row up to yesterday (IST), per segment: bars stored → a trading day;
 *          a weekday without bars → our own live option-chain captures that day with moving prices → a trading day;
 *          else Fyers history for the segment's benchmark that day: data → our own outage (a trading day, reported
 *          as a gap); no data → a holiday. Weekends get no row (absence = closed). An expired benchmark contract has
 *          no Fyers history, so Fyers alone never outweighs our captures (24 Nov 2026: MCX 28–30 Jul were wrongly
 *          marked holidays before the capture evidence; --recheck judges such rows again).
 *   TODAY  from 5 minutes after the open, Fyers' market status (an authorised broker API): NSE closed → holiday;
 *          MCX closed in the morning → evening session only (17:00); still closed after 17:05 → closed all day.
 *
 * Prints one JSON line (what it wrote) for the Feed Guard, which runs it and says what changed.
 */
class CalendarKeepCommand extends Command
{
    protected $signature = 'market:calendar-keep {--today : Only today, from Fyers market status} {--fill : Only the past days} {--recheck : Judge again every holiday the keeper wrote from Fyers history}';

    protected $description = 'Keep the trading calendar current: past days from stored bars (+ Fyers), today from Fyers market status';

    /**
     * calendar segment => run key for hours, Fyers [exchange, segment] in market status, and the segments whose bars are
     * the evidence (the MCX calendar is read as MCX_FUT, but the futures themselves are filed under MCX_FO).
     */
    private const SEGMENTS = [
        'NSE_IDX' => ['run' => 'nse', 'status' => [10, 11], 'bars_from' => ['NSE_IDX']],
        'MCX_FUT' => ['run' => 'mcx', 'status' => [11, 20], 'bars_from' => ['MCX_FUT', 'MCX_FO']],
    ];

    public function handle(MarketSession $session, FyersSidecarClient $fyers): int
    {
        $out = ['filled' => [], 'today' => [], 'gaps' => [], 'errors' => []];
        $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
        foreach (self::SEGMENTS as $code => $spec) {
            $segmentId = DB::table('exchange_segments')->where('code', $code)->value('id');
            if ($segmentId === null) {
                continue;
            }
            try {
                if ($this->option('recheck')) {
                    $this->recheck((int) $segmentId, $code, $spec, $session, $fyers, $out);

                    continue;
                }
                if (! $this->option('today')) {
                    $this->fill((int) $segmentId, $code, $spec, $today, $session, $fyers, $out);
                }
                if (! $this->option('fill')) {
                    $this->today((int) $segmentId, $code, $spec, $session, $fyers, $out);
                }
            } catch (Throwable $e) {
                $out['errors'][] = "{$code}: ".class_basename($e).': '.mb_substr($e->getMessage(), 0, 200);
            }
        }
        Cache::forget('market-session:calendar');
        $this->line((string) json_encode($out, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    private function fill(int $segmentId, string $code, array $spec, CarbonImmutable $today, MarketSession $session,
        FyersSidecarClient $fyers, array &$out): void
    {
        $last = TradingCalendarDay::where('exchange_segment_id', $segmentId)->max('date');
        if ($last === null) {
            return;  // never bootstrapped: TradingCalendarBootstrapper's job, not a gap filler's
        }
        $instrumentIds = DB::table('instruments')->whereIn('exchange_segment_id',
            DB::table('exchange_segments')->whereIn('code', $spec['bars_from'])->pluck('id'))->pluck('id')->all();
        for ($d = CarbonImmutable::parse($last, 'Asia/Kolkata')->addDay(); $d->lt($today); $d = $d->addDay()) {
            if ($d->isWeekend()) {
                // a curated weekend special session (muhurat on a Sunday, a special Saturday; doc 103) is a trading day
                $sp = SessionCatalog::specialSessions($spec['run'])[$d->toDateString()] ?? null;
                if ($sp !== null) {
                    $this->writeSpecial($segmentId, $d, $sp);
                    $out['filled'][] = "{$code} {$d->toDateString()} special {$sp['open']}-{$sp['close']}";
                }

                continue;
            }
            $from = $d->utc()->toDateTimeString();
            $to = $d->addDay()->utc()->toDateTimeString();
            $hasBars = $instrumentIds !== [] && DB::table('instrument_bars')->whereIn('instrument_id', $instrumentIds)
                ->where('ts_utc', '>=', $from)->where('ts_utc', '<', $to)->exists();
            [$trading, $source] = $hasBars ? [true, 'observed'] : $this->judgeWithoutBars($code, $spec, $d, $fyers, $out);
            $hours = $session->hours($spec['run'], $d->setTime(12, 0));
            $this->write($segmentId, $d, $trading, $hours, $source);
            $out['filled'][] = "{$code} {$d->toDateString()} ".($trading ? 'trading' : 'holiday');
        }
    }

    /** @return array{0: bool, 1: string} trading?, source */
    private function judgeWithoutBars(string $code, array $spec, CarbonImmutable $d, FyersSidecarClient $fyers, array &$out): array
    {
        $names = collect(config('marketdata.capture.underlyings', []))
            ->filter(fn ($u) => (($u['session'] ?? '') === 'mcx') === ($spec['run'] === 'mcx'))->pluck('name')->all();
        // moving = one contract's price changed during the day (several expiries differ even on frozen holiday boards)
        $moving = $names !== [] && DB::table('option_chain_captures')->whereIn('underlying', $names)
            ->where('source', '!=', 'bhavcopy')
            ->where('captured_at', '>=', $d->utc()->toDateTimeString())->where('captured_at', '<', $d->addDay()->utc()->toDateTimeString())
            ->select('underlying', 'expiry_date')->groupBy('underlying', 'expiry_date')->havingRaw('COUNT(DISTINCT future_ref) > 1')->exists();
        if ($moving) {
            return [true, 'observed-captures'];
        }
        if ($this->fyersHasBars($code, $d, $fyers)) {
            $out['gaps'][] = "{$code} {$d->toDateString()}: Fyers has bars, we stored none (our outage)";

            return [true, 'fyers-history'];
        }

        return [false, 'fyers-history'];
    }

    /** Judge again every day the keeper decided WITHOUT our own bars (Fyers history or capture evidence). */
    private function recheck(int $segmentId, string $code, array $spec, MarketSession $session, FyersSidecarClient $fyers, array &$out): void
    {
        foreach (TradingCalendarDay::where('exchange_segment_id', $segmentId)
            ->whereIn('source', ['fyers-history', 'observed-captures'])->get() as $row) {
            $d = CarbonImmutable::parse($row->date->toDateString(), 'Asia/Kolkata');
            [$trading, $source] = $this->judgeWithoutBars($code, $spec, $d, $fyers, $out);
            if ($trading !== (bool) $row->is_trading_day || $source !== $row->source) {
                $this->write($segmentId, $d, $trading, $session->hours($spec['run'], $d->setTime(12, 0)), $source);
                $out['filled'][] = "{$code} {$d->toDateString()} ".($trading ? 'trading' : 'holiday')." (re-judged: {$source})";
            }
        }
    }

    private function today(int $segmentId, string $code, array $spec, MarketSession $session, FyersSidecarClient $fyers,
        array &$out): void
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        if ($now->isWeekend()) {
            return;
        }
        $day = $now->startOfDay();
        $row = TradingCalendarDay::where('exchange_segment_id', $segmentId)->whereDate('date', $day)->first();
        $hours = $session->hours($spec['run'], $now);
        $usual = ['nse' => '09:15', 'mcx' => '09:00'][$spec['run']];
        $openAt = $now->setTimeFromTimeString($usual)->addMinutes(5);
        if ($now->lt($openAt)) {
            return;   // judged only once the market should have been open for 5 minutes
        }
        $closeAt = $now->setTimeFromTimeString(substr((string) ($hours['close'] ?? ['nse' => '15:30', 'mcx' => '23:30'][$spec['run']]), 0, 5));
        if ($now->gte($closeAt)) {
            return;   // after the close Fyers says CLOSED for every day: that is not a holiday (4 Dec 2026: every NSE day
                      // from 24 Nov was written as a holiday at ~15:41 IST although it had a full day of bars)
        }
        $status = $this->status($fyers, $spec['status']);
        if ($status === null) {
            return;
        }
        $open = str_starts_with($status, 'OPEN');
        if ($spec['run'] === 'mcx' && ! $open) {
            $eveningAt = $now->setTimeFromTimeString((string) config('market_holidays.evening_open', '17:00'))->addMinutes(5);
            $what = $now->lt($eveningAt) ? 'evening' : 'closed';
        } else {
            $what = $open ? 'trading' : 'closed';
        }
        $current = $row === null ? null : (! $row->is_trading_day ? 'closed'
            : (substr((string) $row->session_open, 0, 5) === config('market_holidays.evening_open', '17:00') ? 'evening' : 'trading'));
        if ($what === 'trading' && $current === 'evening'
            && $now->gte($now->setTimeFromTimeString((string) config('market_holidays.evening_open', '17:00')))) {
            return;   // the evening session opened as expected on an evening-only day: nothing changed (24 Nov 17:03 IST)
        }
        if ($current === $what || ($what === 'trading' && $row === null && $session->holiday($spec['run'], $now) === null)) {
            return;   // already known; a normal open day is written by the nightly fill (a listed holiday that trades is written)
        }
        if ($what === 'closed' && $this->hasBarsOn($spec, $day)) {
            return;   // bars stored today: the market traded, whatever the status says
        }
        if ($what === 'evening') {
            $hours = ['open' => (string) config('market_holidays.evening_open', '17:00')] + ($hours ?? []);
        }
        $this->write($segmentId, $day, $what !== 'closed', $hours, 'fyers-market-status');
        $out['today'][] = "{$code} {$day->toDateString()} {$what} (Fyers: {$status})";
    }

    private function hasBarsOn(array $spec, CarbonImmutable $day): bool
    {
        $ids = DB::table('instruments')->whereIn('exchange_segment_id',
            DB::table('exchange_segments')->whereIn('code', $spec['bars_from'])->pluck('id'))->pluck('id')->all();

        return $ids !== [] && DB::table('instrument_bars')->whereIn('instrument_id', $ids)
            ->where('ts_utc', '>=', $day->utc()->toDateTimeString())->where('ts_utc', '<', $day->addDay()->utc()->toDateTimeString())->exists();
    }

    /** @param  array{name: string, open: string, close: string}  $sp */
    private function writeSpecial(int $segmentId, CarbonImmutable $d, array $sp): void
    {
        $values = ['is_trading_day' => true, 'session_open' => $sp['open'].':00', 'session_close' => $sp['close'].':00',
            'special_session' => true, 'source' => 'catalog-special'];
        $row = TradingCalendarDay::where('exchange_segment_id', $segmentId)->whereDate('date', $d->toDateString())->first();
        $row ? $row->update($values) : TradingCalendarDay::create(['exchange_segment_id' => $segmentId, 'date' => $d->toDateString()] + $values);
    }

    private function write(int $segmentId, CarbonImmutable $d, bool $trading, ?array $hours, string $source): void
    {
        $values = ['is_trading_day' => $trading, 'session_open' => ($hours['open'] ?? '09:15').':00',
            'session_close' => ($hours['close'] ?? '15:30').':00', 'special_session' => false, 'source' => $source];
        // whereDate, not updateOrCreate: the date column's stored form differs by driver (SQLite keeps a time part)
        $row = TradingCalendarDay::where('exchange_segment_id', $segmentId)->whereDate('date', $d->toDateString())->first();
        $row ? $row->update($values) : TradingCalendarDay::create(['exchange_segment_id' => $segmentId, 'date' => $d->toDateString()] + $values);
    }

    private function status(FyersSidecarClient $fyers, array $want): ?string
    {
        $rows = $fyers->marketStatus()['marketStatus'] ?? [];
        foreach ($rows as $r) {
            if ((int) ($r['exchange'] ?? 0) === $want[0] && (int) ($r['segment'] ?? 0) === $want[1]
                && ($r['market_type'] ?? '') === 'NORMAL') {
                return (string) $r['status'];
            }
        }

        return null;
    }

    /** Fyers has 1-minute bars for the segment's benchmark that day (an index, or the nearest MCX future). */
    private function fyersHasBars(string $code, CarbonImmutable $d, FyersSidecarClient $fyers): bool
    {
        $symbol = $code === 'NSE_IDX' ? 'NSE:NIFTY50-INDEX' : DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->where('m.provider', 'fyers')->where('i.canonical_key', 'like', 'MCX:CRUDEOIL:FUT:%')
            ->where('i.canonical_key', '>', 'MCX:CRUDEOIL:FUT:'.$d->format('Ymd'))
            ->orderBy('i.canonical_key')->value('m.provider_symbol');
        if ($symbol === null) {
            return true;   // cannot tell: never mark a holiday without evidence
        }
        $r = $fyers->history($symbol, '1', $d->toDateString(), $d->toDateString());

        return ($r['candles'] ?? []) !== [];
    }
}
