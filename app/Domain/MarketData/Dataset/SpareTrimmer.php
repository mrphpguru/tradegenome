<?php

namespace App\Domain\MarketData\Dataset;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps spare copies from growing forever (doc 18 D5, owner 27 Nov: the Feed Guard takes care of it by itself).
 * Older than marketdata.dataset.spare_retention_days, a SPARE copy (option_chain_spare_* board, or a non-primary futures
 * quote) is removed only where the primary has the SAME minute; the main chain table is never trimmed; kept for good: every minute the primary missed (the
 * stand-in), one sample per hour (the :00 minute, so agreement can still be checked), all bhavcopy rows, all raw bars
 * (small). The primary's data is never touched.
 */
final class SpareTrimmer
{
    public function __construct(private readonly PrimarySource $primary) {}

    /** @return array{chain_captures: int, chain_strikes: int, quotes: int, before: string} */
    public function trim(?CarbonImmutable $now = null, bool $dry = false, int $batch = 2000): array
    {
        $days = max(7, (int) config('marketdata.dataset.spare_retention_days', 30));
        $before = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('Asia/Kolkata')->subDays($days)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $out = ['chain_captures' => 0, 'chain_strikes' => 0, 'quotes' => 0, 'before' => $before];

        // spare boards (their own tables): removed where the main table holds the PRIMARY's board for that minute
        $underlyings = DB::table('option_chain_spare_captures')->where('captured_at', '<', $before)->distinct()->pluck('underlying');
        foreach ($underlyings as $u) {
            $primary = $this->primary->chains((string) $u);
            while (true) {
                $ids = DB::table('option_chain_spare_captures as s')
                    ->join('option_chain_captures as p', fn ($j) => $j->on('p.underlying', '=', 's.underlying')
                        ->on('p.expiry_date', '=', 's.expiry_date')->on('p.captured_at', '=', 's.captured_at'))
                    ->where('s.underlying', $u)->where('s.captured_at', '<', $before)->where('s.source', '!=', $primary)
                    ->where('p.source', $primary)->whereRaw($this->notHourSample('s.captured_at'))
                    ->limit($batch)->pluck('s.id')->all();
                if ($ids === []) {
                    break;
                }
                $out['chain_strikes'] += DB::table('option_chain_spare_strikes')->whereIn('capture_id', $ids)->count();
                $out['chain_captures'] += count($ids);
                if ($dry) {
                    break;
                }
                DB::table('option_chain_spare_strikes')->whereIn('capture_id', $ids)->delete();
                DB::table('option_chain_spare_captures')->whereIn('id', $ids)->delete();
            }
        }

        $primaryQ = $this->primary->quotes();
        $spare = fn () => DB::table('instrument_quotes as s')
            ->join('instrument_quotes as p', fn ($j) => $j->on('p.instrument_id', '=', 's.instrument_id')->on('p.ts_utc', '=', 's.ts_utc'))
            ->where('s.ts_utc', '<', $before)->where('s.provider', '!=', $primaryQ)->where('p.provider', $primaryQ)
            ->whereRaw($this->notHourSample('s.ts_utc'));
        if ($dry) {
            $out['quotes'] = $spare()->count();
        } else {
            while (($keys = $spare()->limit($batch)->get(['s.instrument_id', 's.provider', 's.ts_utc']))->isNotEmpty()) {
                foreach ($keys->groupBy(fn ($k) => $k->instrument_id.'|'.$k->provider) as $group) {
                    $out['quotes'] += DB::table('instrument_quotes')->where('instrument_id', $group->first()->instrument_id)
                        ->where('provider', $group->first()->provider)->whereIn('ts_utc', $group->pluck('ts_utc')->all())->delete();
                }
            }
        }

        return $out;
    }

    private function notHourSample(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "cast(strftime('%M', {$column}) as integer) != 0"
            : "minute({$column}) != 0";
    }
}
