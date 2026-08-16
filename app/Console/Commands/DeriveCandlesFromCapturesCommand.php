<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\LegacyCandleWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill 1-min candle holes for an instrument from our own option-chain capture stream.
 *
 * SmartAPI historical is the authoritative m1 candle source, but its coverage for MCX
 * GOLD/SILVER is sparse (~85%). Every option-chain capture, however, already records the
 * front-future reference (`future_ref` + `future_oi`) at ~1-min cadence — denser than
 * SmartAPI for those two — so a captured minute is a minute the market was open and for
 * which we hold a real print. This command derives a close-only m1 bar (O=H=L=C=future_ref,
 * volume=null, oi=future_oi) for any captured minute missing a candle, tagged
 * source='kotak_capture_derived'. It NEVER overwrites an existing bar, so SmartAPI stays
 * authoritative where it has data. Idempotent: re-running only inserts still-missing minutes.
 */
class DeriveCandlesFromCapturesCommand extends Command
{
    protected $signature = 'market:derive-candles-from-captures
        {--instrument=GOLD,SILVER : Comma-separated underlyings to fill}
        {--from= : First IST day to fill (Y-m-d); defaults to --to}
        {--to= : Last IST day to fill (Y-m-d); defaults to yesterday IST}
        {--today : Fill today (IST) — for the post-close scheduled run, which fires same-day so weekdays() gates correctly}
        {--dry : Report what would be inserted without writing}';

    protected $description = 'Fill missing m1 candles from option-chain capture future_ref (own-data fallback).';

    /** IST session window [open, close] per market-candle segment. */
    private const SESSION = [
        'mcx_fo' => ['09:00', '23:30'],
        'nse_fo' => ['09:15', '15:30'],
        'bse_fo' => ['09:15', '15:30'],
    ];

    private const SOURCE = 'kotak_capture_derived';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $to = match (true) {
            (bool) $this->option('today') => CarbonImmutable::now('Asia/Kolkata')->startOfDay(),
            (bool) $this->option('to') => CarbonImmutable::parse($this->option('to'), 'Asia/Kolkata')->startOfDay(),
            default => CarbonImmutable::now('Asia/Kolkata')->subDay()->startOfDay(),
        };
        $from = $this->option('from')
            ? CarbonImmutable::parse($this->option('from'), 'Asia/Kolkata')->startOfDay()
            : $to;

        $instruments = collect(explode(',', (string) $this->option('instrument')))
            ->map(fn ($s) => strtoupper(trim($s)))->filter()->values();

        $grandInserted = 0;

        foreach ($instruments as $instrument) {
            $template = $this->template($instrument);
            if ($template === null) {
                $this->warn(sprintf('%-11s no existing candle series — skipped (cannot resolve segment)', $instrument));
                continue;
            }
            $window = self::SESSION[$template->segment] ?? null;
            if ($window === null) {
                $this->warn(sprintf('%-11s segment %s has no session window — skipped', $instrument, $template->segment));
                continue;
            }

            for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                if ($day->isWeekend()) {
                    continue;
                }
                $grandInserted += $this->fillDay($instrument, $template, $window, $day, $dry);
            }
        }

        $this->info(sprintf('%s — %d candle(s) %s total.', $dry ? 'DRY RUN' : 'Done', $grandInserted, $dry ? 'would be inserted' : 'inserted'));

        return self::SUCCESS;
    }

    private function fillDay(string $instrument, object $template, array $window, CarbonImmutable $day, bool $dry): int
    {
        [$openIst, $closeIst] = $window;
        $winFrom = CarbonImmutable::parse("{$day->toDateString()} {$openIst}", 'Asia/Kolkata');
        $winTo = CarbonImmutable::parse("{$day->toDateString()} {$closeIst}", 'Asia/Kolkata');

        // Existing candle minutes (any source) inside the window — the set we must not touch.
        $existing = DB::table('market_candles')
            ->where('instrument', $instrument)->where('granularity', 'm1')
            ->whereBetween('ts', [$winFrom->format('Y-m-d H:i:s'), $winTo->format('Y-m-d H:i:s')])
            ->pluck('ts')
            ->map(fn ($ts) => CarbonImmutable::parse($ts)->format('Y-m-d H:i'))
            ->flip();

        // Captures for the IST day; bucket to the last future_ref seen in each IST minute.
        $captures = DB::table('option_chain_captures')
            ->where('underlying', $instrument)->where('status', 'ok')
            ->where('future_ref', '>', 0)
            ->whereBetween('captured_at', [$day->startOfDay()->utc()->format('Y-m-d H:i:s'), $day->endOfDay()->utc()->format('Y-m-d H:i:s')])
            ->orderBy('captured_at')
            ->get(['captured_at', 'future_ref', 'future_oi']);

        $byMinute = [];
        foreach ($captures as $cap) {
            $ist = CarbonImmutable::parse($cap->captured_at, 'UTC')->setTimezone('Asia/Kolkata');
            if ($ist->lessThan($winFrom) || $ist->greaterThan($winTo)) {
                continue; // stray warm-up / post-close capture outside the session
            }
            $byMinute[$ist->format('Y-m-d H:i')] = $cap; // last write in the minute wins (ordered asc)
        }

        $now = now();
        $rows = [];
        foreach ($byMinute as $minute => $cap) {
            if ($existing->has($minute)) {
                continue; // SmartAPI (or prior) bar wins
            }
            $ts = "{$minute}:00";
            // Phase 1 (F2) — the true UTC minute, straight from captured_at (already UTC) before
            // the IST conversion above. `ts` itself is left at its legacy (IST-labeled) value —
            // unchanged — so nothing that reads `ts` today is affected.
            $tsUtc = CarbonImmutable::parse($cap->captured_at, 'UTC')->format('Y-m-d H:i:00');
            $rows[] = [
                'instrument_id' => $template->instrument_id,
                'source_instrument_id' => $template->source_instrument_id,
                'instrument' => $instrument,
                'segment' => $template->segment,
                'source' => self::SOURCE,
                'granularity' => 'm1',
                'contract_expiry' => $template->contract_expiry,
                'ts' => $ts,
                'ts_utc' => $tsUtc,
                'open' => $cap->future_ref,
                'high' => $cap->future_ref,
                'low' => $cap->future_ref,
                'close' => $cap->future_ref,
                'volume' => null,
                'oi' => $cap->future_oi,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->line(sprintf(
            '  %s %s  captured=%d existing=%d fillable=%d',
            $day->toDateString(), str_pad($instrument, 11), count($byMinute), $existing->count(), count($rows),
        ));

        if (! $dry && $rows !== []) {
            LegacyCandleWriteGuard::check('DeriveCandlesFromCapturesCommand');
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('market_candles')->insert($chunk);
            }
        }

        return count($rows);
    }

    /** An existing candle row for the instrument — carries the segment / id shape derived rows must match. */
    private function template(string $instrument): ?object
    {
        return DB::table('market_candles')
            ->where('instrument', $instrument)->where('granularity', 'm1')
            ->orderByDesc('ts')
            ->first(['segment', 'contract_expiry', 'instrument_id', 'source_instrument_id']);
    }
}
