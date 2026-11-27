<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Acquisition\Services\InstrumentQuotePoll;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Are per-expiry futures quotes (OI, depth, circuit — NOT backfillable) arriving? For the Feed Guard (market:health-json).
 *
 * Owner 27 Nov 2026: "what you did must be taken care of by the feed bot; its job is to keep the feed 100%". SmartAPI
 * refused every poll for four days (24–27 Nov) and nothing noticed; the NSE/BSE December contracts were never collected
 * because their tokens were held by expired contracts. Two facts, from the poll's own watch set (one owner):
 *   sessions — per open session: newest quote age and how many of its contracts the last batch had;
 *   missing  — a product's FRONT-MONTH contract that is not in the watch set (no token, no capability).
 */
final class FuturesQuoteHealth
{
    public const STALE_MIN = 3;

    public function __construct(private readonly InstrumentQuotePoll $poll, private readonly MarketSession $session) {}

    /** @return array{sessions: list<array<string, mixed>>, missing: list<array<string, string>>, last_error: ?array} */
    public function snapshot(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $watch = $this->poll->watchSet($now);
        $instruments = DB::table('instruments as i')->join('exchange_segments as s', 's.id', '=', 'i.exchange_segment_id')
            ->whereIn('i.id', array_keys($watch))->get(['i.id', 'i.product_id', 's.code']);

        $bySession = [];
        foreach ($instruments as $i) {
            $key = $this->session->sessionKeyForSegment((string) $i->code);
            if ($key !== null) {
                $bySession[$key][] = (int) $i->id;
            }
        }

        $sessions = [];
        foreach ($bySession as $key => $ids) {
            $open = $this->session->isOpen($key, $now);
            $last = DB::table('instrument_quotes')->whereIn('instrument_id', $ids)->max('ts_utc');
            $batch = $last === null ? collect() : DB::table('instrument_quotes')->whereIn('instrument_id', $ids)
                ->where('ts_utc', $last)->get(['instrument_id', 'provider', 'open_interest']);
            $have = $batch->pluck('instrument_id')->unique()->count();
            // who carried the newest minute; a contract carried by a source other than its first one = on backup
            $servedBy = $batch->countBy('provider')->sortKeys()->all();
            // a contract WITHOUT its primary's row this minute = carried by a backup (spare copies beside it don't count)
            $backup = $batch->groupBy('instrument_id')->filter(fn ($rows, $id) => ! $rows->contains('provider', $watch[$id]['provider'] ?? null));
            $noOi = $backup->filter(fn ($rows) => $rows->whereNotNull('open_interest')->isEmpty())->count();
            $age = $last === null ? null : (int) floor(($now->getTimestamp() - CarbonImmutable::parse($last, 'UTC')->getTimestamp()) / 60);
            $grace = ($this->session->minutesSinceOpen($key, $now) ?? 99) < self::STALE_MIN;
            $status = match (true) {
                ! $open => 'closed',
                $grace => 'ok',
                $age === null || $age > self::STALE_MIN => 'stale',
                $have < count($ids) => 'partial',
                default => 'ok',
            };
            $sessions[] = ['session' => $key, 'open' => $open, 'status' => $status, 'age' => $age, 'have' => $have,
                'expected' => count($ids), 'served_by' => $servedBy, 'backup' => $backup->count(), 'backup_no_oi' => $noOi];
        }

        $err = Cache::get(InstrumentQuotePoll::LAST_ERROR);
        $recent = is_array($err) && CarbonImmutable::parse($err['at'])->gt($now->subMinutes(10)) ? $err : null;

        return ['sessions' => $sessions, 'missing' => $this->missingFrontMonths($watch, $now), 'last_error' => $recent];
    }

    /**
     * @param  array<int, mixed>  $watch
     * @return list<array<string, string>>
     */
    private function missingFrontMonths(array $watch, CarbonImmutable $now): array
    {
        $today = $now->setTimezone('Asia/Kolkata')->toDateString();
        $products = [];
        foreach ($this->poll->quotePolicies() as $p) {
            $products[] = $p->scope_type === 'product' ? (int) $p->scope_id
                : (int) DB::table('instruments')->where('id', $p->scope_id)->value('product_id');
        }
        $out = [];
        foreach (array_unique(array_filter($products)) as $productId) {
            $front = DB::table('instruments')->where('product_id', $productId)->where('kind', 'future')->where('is_active', true)
                ->where('expiry_date', '>=', $today)->orderBy('expiry_date')->first(['id', 'canonical_key', 'expiry_date']);
            if ($front === null || isset($watch[$front->id])) {
                continue;
            }
            $token = DB::table('provider_instrument_map')->where('instrument_id', $front->id)
                ->whereIn('provider', InstrumentQuotePoll::SOURCES)->where('is_active', true)->exists();
            $out[] = ['contract' => $front->canonical_key, 'expiry' => substr((string) $front->expiry_date, 0, 10),
                'why' => $token ? 'not declared for quotes' : 'no broker token mapped (SmartAPI, Kotak or Fyers)'];
        }

        return $out;
    }
}
