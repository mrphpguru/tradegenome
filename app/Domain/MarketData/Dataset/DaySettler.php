<?php

namespace App\Domain\MarketData\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\MarketData\Acquisition\Services\BarWriter;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After the close: each broker's OWN final 1-minute bars for the day, stored side by side in instrument_bars_raw
 * (doc 18 R1). One request per instrument per broker (a whole day per request), so it costs ~32 requests a day each.
 * The live instrument_bars keeps serving charts and alerts as written live, with ONE approved exception, promote():
 * a minute the live writer took from a fallback broker (marketdata.dataset.promote_from) is replaced by the primary's
 * settled copy once that exists (owner 4 Dec 2026, doc 18 D1 / doc 103 §4b: Fyers misses NSE's 15:29 closing-auction
 * price, so daily bars and previous-day levels were wrong).
 */
final class DaySettler
{
    public function __construct(
        private readonly CandleAcquisitionRegistry $adapters,
        private readonly ActiveCollectionCatalog $collection,
        private readonly BarWriter $writer,
        private readonly PrimarySource $primary,
    ) {}

    /** @return array{promoted: int, restated: int, instruments: int} */
    public function promote(CarbonImmutable $day): array
    {
        $primary = $this->primary->bars();
        $from = array_values(array_diff((array) config('marketdata.dataset.promote_from', ['fyers']), [$primary]));
        $start = $day->setTimezone('Asia/Kolkata')->startOfDay();
        [$lo, $hi] = [$start->utc()->format('Y-m-d H:i:s'), $start->endOfDay()->utc()->format('Y-m-d H:i:s')];
        $out = ['promoted' => 0, 'restated' => 0, 'instruments' => 0];
        if ($from === []) {
            return $out;
        }
        $ids = DB::table('instrument_bars')->where('granularity', 'm1')->whereBetween('ts_utc', [$lo, $hi])
            ->whereIn('provider', $from)->distinct()->pluck('instrument_id');
        foreach (Instrument::query()->whereIn('id', $ids)->orderBy('id')->get() as $instrument) {
            $bars = DB::table('instrument_bars_raw')->where('instrument_id', $instrument->id)->where('granularity', 'm1')
                ->where('provider', $primary)->whereBetween('ts_utc', [$lo, $hi])->orderBy('ts_utc')->get()
                ->map(fn ($r) => new Bar(CarbonImmutable::parse((string) $r->ts_utc, 'UTC'), (float) $r->open, (float) $r->high,
                    (float) $r->low, (float) $r->close, $r->volume !== null ? (float) $r->volume : null,
                    $r->open_interest !== null ? (float) $r->open_interest : null))->all();
            $touched = false;
            foreach ($from as $provider) {
                $r = $this->writer->promote($instrument, Granularity::M1, $provider, $primary, $bars);
                $out['promoted'] += $r['promoted'];
                $out['restated'] += $r['restated'];
                $touched = $touched || $r['promoted'] > 0;
            }
            $out['instruments'] += $touched ? 1 : 0;
        }

        return $out;
    }

    /** @return array<string, array{instruments: int, bars: int, failed: int}> per provider */
    public function settle(CarbonImmutable $day, ?array $providers = null): array
    {
        $providers ??= (array) config('marketdata.dataset.settle_providers', ['smartapi', 'fyers']);
        $from = $day->setTimezone('Asia/Kolkata')->startOfDay();
        $window = new TimeWindow($from->utc(), $from->endOfDay()->utc(), Granularity::M1);
        $out = [];
        foreach ($providers as $provider) {
            $adapter = $this->adapters->for($provider);
            $out[$provider] = ['instruments' => 0, 'bars' => 0, 'failed' => 0];
            if ($adapter === null) {
                continue;
            }
            foreach ($this->instruments($from->toDateString()) as $instrument) {
                if (! $adapter->supports($instrument, Granularity::M1)) {
                    continue;
                }
                $out[$provider]['instruments']++;
                try {
                    $bars = $adapter->fetch($instrument, Granularity::M1, $window);
                } catch (Throwable $e) {
                    $out[$provider]['failed']++;
                    Log::warning('Day settle fetch failed', ['provider' => $provider, 'instrument' => $instrument->canonical_key,
                        'error' => mb_substr($e->getMessage(), 0, 200)]);

                    continue;
                }
                $rows = [];
                foreach ($bars as $b) {
                    $rows[] = ['instrument_id' => $instrument->id, 'granularity' => 'm1', 'provider' => $provider,
                        'ts_utc' => $b->ts->utc()->format('Y-m-d H:i:s'), 'open' => $b->open, 'high' => $b->high, 'low' => $b->low,
                        'close' => $b->close, 'volume' => $b->volume, 'open_interest' => $b->oi !== null ? (int) $b->oi : null,
                        'fetched_at' => now()];
                }
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('instrument_bars_raw')->upsert($chunk, ['instrument_id', 'granularity', 'provider', 'ts_utc'],
                        ['open', 'high', 'low', 'close', 'volume', 'open_interest', 'fetched_at']);
                }
                $out[$provider]['bars'] += count($rows);
            }
        }

        return $out;
    }

    /** @return Collection<int, Instrument> every instrument a bars policy collects that traded that day */
    public function instruments(string $date): Collection
    {
        $ids = collect();
        foreach ($this->collection->activePolicies(ActiveCollectionCatalog::FACT_BARS) as $p) {
            $q = Instrument::query()->where('is_active', true)->where('kind', '!=', Instrument::KIND_CONTINUOUS_FUTURE)
                ->where(fn ($w) => $w->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $date));
            $q = $p->scope_type === 'product' ? $q->where('product_id', $p->scope_id) : $q->whereKey($p->scope_id);
            $ids = $ids->merge($q->pluck('id'));
        }

        return Instrument::query()->whereIn('id', $ids->unique()->all())->orderBy('id')->get();
    }
}
