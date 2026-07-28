<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Provider\Models\Provider;
use App\Domain\MarketData\Provider\Services\ProviderInstrumentResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Market Data Platform · P1 bootstrap. Idempotent, additive, parity-preserving — it builds
 * the Identity + Provider planes ALONGSIDE the existing instrument_master / market_candles
 * (nothing is dropped) and stamps the canonical instrument_id onto existing candles.
 *
 * Steps: providers registry → exchanges/segments → watch-set underlyings+instruments →
 * provider token mapping (from instrument_master) → candle instrument_id backfill →
 * trading-calendar bootstrap (from observed candle dates). Re-runnable.
 */
class MarketDataIdentityMigrateCommand extends Command
{
    protected $signature = 'market:identity-migrate {--dry : Report what would change without writing}';

    protected $description = 'P1: bootstrap the canonical Identity + Provider planes and backfill candle instrument_id.';

    /** The P1 watch set — the one-time identity seed. The runtime watch_set table is P3. */
    private const WATCH = [
        ['underlying' => 'NIFTY',      'name' => 'NIFTY 50',   'asset' => 'index',     'segment' => 'NSE_IDX', 'kind' => 'index',             'master' => ['name' => 'NIFTY',      'symbol' => 'Nifty 50',   'exch' => 'NSE']],
        ['underlying' => 'BANKNIFTY',  'name' => 'NIFTY BANK', 'asset' => 'index',     'segment' => 'NSE_IDX', 'kind' => 'index',             'master' => ['name' => 'BANKNIFTY',  'symbol' => 'Nifty Bank', 'exch' => 'NSE']],
        ['underlying' => 'CRUDEOIL',   'name' => 'Crude Oil',  'asset' => 'commodity', 'segment' => 'MCX_FUT', 'kind' => 'continuous_future', 'master' => ['name' => 'CRUDEOIL',   'symbol' => null,         'exch' => 'MCX']],
        ['underlying' => 'NATURALGAS', 'name' => 'Natural Gas','asset' => 'commodity', 'segment' => 'MCX_FUT', 'kind' => 'continuous_future', 'master' => ['name' => 'NATURALGAS', 'symbol' => null,         'exch' => 'MCX']],
    ];

    // market_group per D11 (docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md §1.1) — both INDIAN
    // today; the column exists so Forex/Crypto/US-equity exchanges slot in later with zero schema
    // change. This command's WATCH list only covers NIFTY/BANKNIFTY/CRUDEOIL/NATURALGAS — BSE
    // (SENSEX) and the other 5 live-captured underlyings (FINNIFTY/MIDCPNIFTY/GOLD/SILVER) are not
    // yet in this seed; expanding WATCH is separate follow-up work, not done here.
    private const EXCHANGES = [
        ['code' => 'NSE', 'group' => Exchange::MARKET_GROUP_INDIAN, 'name' => 'National Stock Exchange', 'country' => 'IN', 'tz' => 'Asia/Kolkata', 'ccy' => 'INR'],
        ['code' => 'MCX', 'group' => Exchange::MARKET_GROUP_INDIAN, 'name' => 'Multi Commodity Exchange', 'country' => 'IN', 'tz' => 'Asia/Kolkata', 'ccy' => 'INR'],
    ];

    private const SEGMENTS = [
        ['code' => 'NSE_IDX', 'exchange' => 'NSE', 'name' => 'NSE Index',      'kind' => 'index',   'open' => '09:15:00', 'close' => '15:30:00'],
        ['code' => 'MCX_FUT', 'exchange' => 'MCX', 'name' => 'MCX Futures',    'kind' => 'futures', 'open' => '09:00:00', 'close' => '23:30:00'],
    ];

    public function handle(InstrumentRegistry $registry, ProviderInstrumentResolver $providers): int
    {
        $dry = (bool) $this->option('dry');
        if ($dry) {
            $this->warn('DRY RUN — no writes.');
        }

        $this->seedProviders($dry);
        $segments = $this->seedExchangesAndSegments($dry);
        if ($dry) {
            $this->info('Dry run complete (identity/provider/calendar writes skipped).');

            return self::SUCCESS;
        }

        $instruments = $this->seedWatchIdentity($registry, $segments);
        $this->mapProviders($providers, $instruments);
        $this->backfillCandleInstrumentId($instruments);
        $this->bootstrapCalendar($segments);
        $this->seedWatchSet($instruments);

        $this->newLine();
        $this->info('P1 identity migration complete.');
        $this->reportUnmappedCandles();

        return self::SUCCESS;
    }

    private function seedProviders(bool $dry): void
    {
        foreach ([
            ['key' => 'smartapi', 'name' => 'Angel One SmartAPI', 'priority' => 10],
            ['key' => 'kotak',    'name' => 'Kotak Neo',          'priority' => 20],
            ['key' => 'bhavcopy', 'name' => 'Exchange Bhavcopy',  'priority' => 30],
        ] as $p) {
            $this->line("provider: {$p['key']}");
            if (! $dry) {
                Provider::updateOrCreate(['key' => $p['key']], ['name' => $p['name'], 'priority' => $p['priority'], 'enabled' => true]);
            }
        }
    }

    /** @return array<string, ExchangeSegment> keyed by segment code */
    private function seedExchangesAndSegments(bool $dry): array
    {
        $exchanges = [];
        foreach (self::EXCHANGES as $e) {
            $this->line("exchange: {$e['code']}");
            if (! $dry) {
                $exchanges[$e['code']] = Exchange::updateOrCreate(
                    ['code' => $e['code']],
                    ['market_group' => $e['group'], 'name' => $e['name'], 'country' => $e['country'], 'timezone' => $e['tz'], 'currency' => $e['ccy']],
                );
            }
        }

        $segments = [];
        foreach (self::SEGMENTS as $s) {
            $this->line("segment: {$s['code']}");
            if (! $dry) {
                $segments[$s['code']] = ExchangeSegment::updateOrCreate(
                    ['code' => $s['code']],
                    [
                        'exchange_id' => $exchanges[$s['exchange']]->id,
                        'name' => $s['name'], 'kind' => $s['kind'],
                        'session_open' => $s['open'], 'session_close' => $s['close'],
                    ],
                );
            }
        }

        return $segments;
    }

    /**
     * @param  array<string, ExchangeSegment>  $segments
     * @return array<string, Instrument> keyed by underlying symbol
     */
    private function seedWatchIdentity(InstrumentRegistry $registry, array $segments): array
    {
        $out = [];
        foreach (self::WATCH as $w) {
            $segment = $segments[$w['segment']];
            $underlying = Underlying::updateOrCreate(
                ['exchange_segment_id' => $segment->id, 'symbol' => $w['underlying']],
                ['name' => $w['name'], 'asset_class' => $w['asset']],
            );

            $symbol = $w['kind'] === Instrument::KIND_CONTINUOUS_FUTURE ? $w['underlying'].'!1' : $w['underlying'];
            $key = $registry->canonicalKey($segment->code, $w['underlying'], $w['kind']);
            $instrument = $registry->ensure($key, [
                'underlying_id' => $underlying->id,
                'exchange_segment_id' => $segment->id,
                'kind' => $w['kind'],
                'symbol' => $symbol,
                'display_name' => $w['name'],
                'roll_rule' => $w['kind'] === Instrument::KIND_CONTINUOUS_FUTURE ? 'provider_native' : null,
                'adjustment' => $w['kind'] === Instrument::KIND_CONTINUOUS_FUTURE ? 'none' : null,
                'is_active' => true,
            ]);

            $out[$w['underlying']] = $instrument;
            $this->line("instrument: {$key} (#{$instrument->id})");
        }

        return $out;
    }

    /** @param array<string, Instrument> $instruments */
    private function mapProviders(ProviderInstrumentResolver $providers, array $instruments): void
    {
        foreach (self::WATCH as $w) {
            $instrument = $instruments[$w['underlying']];
            $row = $this->resolveMasterRow($w);
            if ($row === null) {
                $this->warn("  no instrument_master row for {$w['underlying']} — provider mapping skipped (resolve later).");

                continue;
            }

            $providers->map($instrument, (string) $row->source, (string) $row->instrument_token, [
                'provider_symbol' => $row->symbol,
                'provider_segment' => $row->exchange,
                'last_verified_at' => now(),
            ]);
            $this->line("  map {$w['underlying']} → {$row->source}:{$row->instrument_token}");
        }
    }

    private function resolveMasterRow(array $w): ?InstrumentMaster
    {
        $q = InstrumentMaster::query()
            ->where('exchange', $w['master']['exch'])
            ->where('name', $w['master']['name']);

        if ($w['kind'] === Instrument::KIND_CONTINUOUS_FUTURE) {
            // Continuous series is fetched from the active (current) front-month contract token.
            return $q->where('instrument_type', 'FUTCOM')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', now()->toDateString())
                ->orderBy('expiry_date')
                ->first();
        }

        if ($w['master']['symbol'] !== null) {
            $q->where('symbol', $w['master']['symbol']);
        }

        return $q->first();
    }

    /** @param array<string, Instrument> $instruments */
    private function backfillCandleInstrumentId(array $instruments): void
    {
        foreach ($instruments as $underlying => $instrument) {
            $n = MarketCandle::query()->where('instrument', $underlying)->update(['instrument_id' => $instrument->id]);
            $this->line("  candles: {$underlying} → instrument_id={$instrument->id} ({$n} rows)");
        }
    }

    /** @param array<string, ExchangeSegment> $segments */
    private function bootstrapCalendar(array $segments): void
    {
        $map = [
            'NSE_IDX' => ['NIFTY', 'BANKNIFTY', '09:15:00', '15:30:00'],
            'MCX_FUT' => ['CRUDEOIL', 'NATURALGAS', '09:00:00', '23:30:00'],
        ];

        foreach ($map as $segCode => [$a, $b, $open, $close]) {
            $segment = $segments[$segCode] ?? null;
            if ($segment === null) {
                continue;
            }

            $dates = MarketCandle::query()
                ->whereIn('instrument', [$a, $b])
                ->selectRaw('DISTINCT DATE(ts) d')
                ->orderBy('d')
                ->pluck('d');

            $count = 0;
            foreach ($dates as $d) {
                TradingCalendarDay::updateOrCreate(
                    ['exchange_segment_id' => $segment->id, 'date' => $d],
                    ['is_trading_day' => true, 'session_open' => $open, 'session_close' => $close, 'source' => 'observed'],
                );
                $count++;
            }
            $this->line("  calendar: {$segCode} → {$count} trading days (observed)");
        }
    }

    /**
     * Seed the watch_set for the onboarded instruments (m1 + d1, smartapi, 5y) so the acquisition
     * engine (market:sync-candles) has work. Idempotent.
     *
     * @param  array<string, Instrument>  $instruments
     */
    private function seedWatchSet(array $instruments): void
    {
        foreach ($instruments as $underlying => $instrument) {
            foreach (['m1', 'd1'] as $tf) {
                \App\Domain\MarketData\Acquisition\Models\WatchSetEntry::updateOrCreate(
                    ['instrument_id' => $instrument->id, 'timeframe' => $tf, 'provider' => 'smartapi'],
                    ['history_years' => 5, 'priority' => 100, 'is_active' => true],
                );
            }
            $this->line("  watch_set: {$underlying} m1,d1 via smartapi");
        }
    }

    private function reportUnmappedCandles(): void
    {
        $unmapped = MarketCandle::query()->whereNull('instrument_id')->count();
        if ($unmapped > 0) {
            $this->warn("  ⚠ {$unmapped} candle row(s) still have no instrument_id (outside the P1 watch set).");
        } else {
            $this->info('  ✓ every candle row has an instrument_id.');
        }
    }
}
