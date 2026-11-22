<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Console\Commands\OnboardCoinDcxCommand;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\DTOs\BarWriteResult;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CoinDCX 1-minute bars into the one store (docs/api-work/14 P3), always through {@see BarWriter}:
 *
 *   - history(): Sentinel's archive of the venue (sentinel_raw_candles, 1- and 15-minute) — a one-time move, idempotent;
 *   - records(): standard bar records from a file (any instrument / provider / granularity) — Python jobs write here;
 *   - fromBus(): the feed worker's completed minutes (Redis streams md:feed:coindcx:<pair>, live/bus.py), every minute.
 *
 * Only a minute's FIRST settled observation is written (bus records with revision 0). Sentinel's rule is "the first
 * observation fetched after the settle window wins; a later different copy is a revision, counted, never applied" — so
 * a revision is not offered to the writer, whose grace window would otherwise restate the bar. That keeps the store
 * answering exactly as Sentinel's own copy, which P3 proves before Sentinel reads from here.
 */
final class CoinDcxBarIngest
{
    private const PROVIDER = 'coindcx';

    private const HISTORY_CHUNK = 5000;

    public const STREAM_PREFIX = 'md:feed:coindcx:';

    public function __construct(private readonly BarWriter $writer) {}

    /** @return array<string, Instrument> CoinDCX pair → its platform instrument */
    public function instruments(): array
    {
        $spec = json_decode((string) file_get_contents(base_path(OnboardCoinDcxCommand::CONTRACT)), true, flags: JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($spec['markets'] as $m) {
            $instrument = Instrument::query()->where('canonical_key', "{$spec['venue']['code']}:{$m['symbol']}:PERP")->first();
            if ($instrument !== null) {
                $out[$m['pair']] = $instrument;
            }
        }

        return $out;
    }

    /**
     * Standard bar records (contracts/market_record.schema.json) from a JSONL file — the recorded minutes Sentinel's
     * exporter wrote (live/export_bars.py) — written before the archive, so the recording's copy of a minute stands.
     *
     * @return array<int, BarWriteResult> per instrument id
     */
    public function records(string $path): array
    {
        $groups = [];
        foreach (new \SplFileObject($path) as $line) {
            if (trim((string) $line) === '') {
                continue;
            }
            $rec = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);
            $groups[$rec['instrument_id'].'|'.$rec['granularity'].'|'.$rec['provider']][] = $rec;
        }
        $out = [];
        foreach ($groups as $records) {
            $id = (int) $records[0]['instrument_id'];
            $instrument = Instrument::query()->findOrFail($id);
            $out[$id] ??= BarWriteResult::zero();
            foreach (array_chunk($records, self::HISTORY_CHUNK) as $chunk) {
                $out[$id] = $out[$id]->merge($this->writer->write($instrument, Granularity::from($records[0]['granularity']),
                    (string) $records[0]['provider'], BarGrade::ObservedPrimary, array_map(fn ($r) => $this->bar($r), $chunk)));
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $rec a standard bar record */
    private function bar(array $rec): Bar
    {
        return new Bar(CarbonImmutable::parse($rec['open_time'])->utc(), (float) $rec['open'], (float) $rec['high'],
            (float) $rec['low'], (float) $rec['close'], $rec['volume'] === null ? null : (float) $rec['volume']);
    }

    /** Sentinel's archive of one pair at one resolution ('1' or '15' minutes), oldest first, in chunks. */
    public function history(string $pair, Instrument $instrument, ?callable $progress = null, string $resolution = '1'): BarWriteResult
    {
        $result = BarWriteResult::zero();
        $after = -1;
        while (true) {
            $rows = DB::table('sentinel_raw_candles')->where('pair', $pair)->where('resolution', $resolution)
                ->where('open_ms', '>', $after)->orderBy('open_ms')->limit(self::HISTORY_CHUNK)
                ->get(['open_ms', 'open', 'high', 'low', 'close', 'volume']);
            if ($rows->isEmpty()) {
                return $result;
            }
            $bars = $rows->map(fn ($r) => new Bar(CarbonImmutable::createFromTimestampMs((int) $r->open_ms, 'UTC'),
                (float) $r->open, (float) $r->high, (float) $r->low, (float) $r->close,
                $r->volume === null ? null : (float) $r->volume))->all();
            $result = $result->merge($this->writer->write($instrument, $resolution === '15' ? Granularity::M15 : Granularity::M1,
                self::PROVIDER, BarGrade::ObservedPrimary, $bars));
            $after = (int) $rows->last()->open_ms;
            if ($progress !== null) {
                $progress($after, $rows->count());
            }
        }
    }

    /**
     * The worker's polls since the last one taken, for every CoinDCX instrument. The cursor (the last stream id written)
     * is kept per pair, so a missed run catches up from where it stopped while the stream still holds it (~2 days).
     *
     * @return array<string, BarWriteResult>
     */
    public function fromBus(\Redis $redis): array
    {
        $out = [];
        foreach ($this->instruments() as $pair => $instrument) {
            $key = 'coindcx_bus_cursor:'.$pair;
            $after = (string) Cache::get($key, '0');
            $result = BarWriteResult::zero();
            while (true) {
                // XREAD returns entries strictly after the id on every Redis version (XRANGE's "(id" needs 6.2; the T40
                // runs 6.0, where it failed quietly and the ingest stood still).
                $stream = self::STREAM_PREFIX.$pair;
                $entries = ($redis->xRead([$stream => $after === '0' ? '0-0' : $after], 1000) ?: [])[$stream] ?? [];
                if ($entries === []) {
                    break;
                }
                $bars = [];
                foreach ($entries as $id => $fields) {
                    $msg = json_decode((string) $fields['m'], true);
                    foreach ($msg['final'] ?? [] as $rec) {
                        if ((int) $rec['revision'] === 0) {
                            $bars[] = $this->bar($rec);
                        }
                    }
                    $after = (string) $id;
                }
                $result = $result->merge($this->writer->write($instrument, Granularity::M1, self::PROVIDER, BarGrade::ObservedPrimary, $bars));
                Cache::forever($key, $after);
            }
            $out[$pair] = $result;
        }

        return $out;
    }
}
