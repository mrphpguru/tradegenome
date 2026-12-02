<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Bhavcopy\BhavcopyDownloader;
use App\Domain\MarketData\Bhavcopy\BhavcopyRow;
use App\Domain\MarketData\Bhavcopy\BhavcopySource;
use App\Domain\MarketData\Bhavcopy\McxBhavcopy;
use App\Domain\MarketData\Bhavcopy\NseLegacyFoBhavcopy;
use App\Domain\MarketData\Bhavcopy\UdiffFoBhavcopy;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Backfills the option-chain archive with historical EOD data from exchange bhavcopy
 * (MD-2 ③). Per weekday in range, downloads each needed exchange file once, parses to
 * normalized rows, then writes one source='bhavcopy' capture per underlying for its
 * nearest expiry as-of that day (matching forward-capture's auto-roll). Idempotent
 * via the capture unique key; --overwrite replaces.
 */
final class BhavcopyBackfillService
{
    public function __construct(private readonly BhavcopyDownloader $downloader) {}

    /**
     * @param  array<int, string>|null  $only  restrict to these underlyings
     * @return array<int, array{date: string, underlying: string, status: string, strikes: int}>
     */
    public function backfill(CarbonImmutable $from, CarbonImmutable $to, ?array $only = null, bool $overwrite = false): array
    {
        $map = collect(config('marketdata.backfill.underlyings', []));
        if ($only !== null) {
            $map = $map->only(array_map('strtoupper', $only));
        }

        $results = [];
        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            if ($date->isWeekend()) {
                continue;
            }

            // Download + parse each needed exchange file once for this date.
            $rowsBySource = [];
            foreach ($map->values()->unique() as $sourceKey) {
                $source = $this->source($sourceKey);
                try {
                    $csv = $source ? $this->downloader->csv($source, $date) : null;
                    // No file in the source's own format: try its fallback (NSE: the legacy format before Jan 2024).
                    $fallbackKey = config("marketdata.backfill.sources.{$sourceKey}.fallback");
                    if ($csv === null && is_string($fallbackKey) && ($fallback = $this->source($fallbackKey)) !== null) {
                        $csv = $this->downloader->csv($fallback, $date);
                        $source = $csv !== null ? $fallback : $source;
                    }
                } catch (\Throwable $e) {  // network failure after the downloader's retries: reported, the run goes on
                    $rowsBySource[$sourceKey] = 'download-failed';

                    continue;
                }
                $rowsBySource[$sourceKey] = $csv !== null ? [$source, $source->parse($csv)] : null;
            }

            $all = array_map('strtoupper', (array) config('marketdata.backfill.all_expiries', []));
            foreach ($map as $underlying => $sourceKey) {
                $parsed = $rowsBySource[$sourceKey] ?? null;
                if ($parsed === null || is_string($parsed)) {  // no file (holiday) | 'download-failed' (re-run it)
                    $results[] = ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => $parsed ?? 'no-file', 'strikes' => 0];

                    continue;
                }
                [$source, $rows] = $parsed;
                array_push($results, ...$this->captureDay($underlying, $source, $rows, $date, $overwrite, in_array($underlying, $all, true)));
            }
        }

        return $results;
    }

    /**
     * One capture per expiry kept for this underlying and day: the nearest expiry on/after the date (auto-roll), or
     * every option expiry on/after it when the underlying is listed in marketdata.backfill.all_expiries.
     *
     * @param  array<int, BhavcopyRow>  $rows
     * @return array<int, array{date: string, underlying: string, status: string, strikes: int, expiry?: string}>
     */
    private function captureDay(string $underlying, BhavcopySource $source, array $rows, CarbonImmutable $date, bool $overwrite, bool $allExpiries = false): array
    {
        $fail = fn (string $status) => [['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => $status, 'strikes' => 0]];

        $mine = array_values(array_filter($rows, fn (BhavcopyRow $r) => $r->underlying === $underlying));
        if ($mine === []) {
            return $fail('absent');
        }

        $expiries = collect($mine)->filter(fn (BhavcopyRow $r) => $r->isOption())->pluck('expiry')->unique()
            ->filter(fn ($e) => $e >= $date->toDateString())->sort()->values();
        if ($expiries->isEmpty()) {
            return $fail(collect($mine)->contains(fn (BhavcopyRow $r) => $r->isOption()) ? 'no-expiry' : 'no-options');
        }

        $out = [];
        foreach ($allExpiries ? $expiries->all() : [$expiries->first()] as $expiry) {
            $out[] = $this->captureExpiry($underlying, $source, $mine, $date, $expiry, $overwrite);
        }

        return $out;
    }

    /**
     * @param  array<int, BhavcopyRow>  $mine
     * @return array{date: string, underlying: string, status: string, strikes: int, expiry: string}
     */
    private function captureExpiry(string $underlying, BhavcopySource $source, array $mine, CarbonImmutable $date, string $expiry, bool $overwrite): array
    {
        $options = array_filter($mine, fn (BhavcopyRow $r) => $r->isOption() && $r->expiry === $expiry);

        // Front-month future (nearest on/after the date) — independent of the option
        // expiry, since index futures are monthly while options can be weekly.
        $future = collect($mine)
            ->filter(fn (BhavcopyRow $r) => ! $r->isOption() && $r->expiry >= $date->toDateString())
            ->sortBy('expiry')->first();
        $futureRef = $future?->close;
        $futureOi = $future?->oi;

        $strikes = $this->foldStrikes($options);
        $atm = $futureRef !== null
            ? collect($strikes)->pluck('strike')->sortBy(fn ($s) => abs($s - $futureRef))->first()
            : null;

        // Stamp the EOD instant in the app timezone (UTC) so it round-trips like the
        // forward captures (which use now()); 15:30 IST is stored as 10:00 UTC.
        $capturedAt = CarbonImmutable::parse($date->toDateString().' '.$source->eodTime(), 'Asia/Kolkata')
            ->setTimezone(config('app.timezone', 'UTC'));

        $existing = OptionChainCapture::where('underlying', $underlying)
            ->whereDate('expiry_date', $expiry)->where('captured_at', $capturedAt)->where('source', 'bhavcopy')->first();

        if ($existing !== null && ! $overwrite) {
            return ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => 'exists', 'strikes' => count($strikes), 'expiry' => $expiry];
        }

        DB::transaction(function () use ($existing, $underlying, $source, $expiry, $capturedAt, $futureRef, $futureOi, $atm, $strikes) {
            $existing?->strikes()->delete();
            $existing?->delete();

            $capture = OptionChainCapture::create([
                'underlying' => $underlying, 'exchange' => $source->segment(), 'expiry_date' => $expiry,
                'captured_at' => $capturedAt, 'future_ref' => $futureRef, 'future_oi' => $futureOi,
                'atm_strike' => $atm, 'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'bhavcopy',
            ]);
            $capture->strikes()->createMany(array_values($strikes));
        });

        return ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => 'ok', 'strikes' => count($strikes), 'expiry' => $expiry];
    }

    /**
     * @param  array<int, BhavcopyRow>  $options
     * @return array<string, array<string, mixed>>
     */
    private function foldStrikes(array $options): array
    {
        $rows = [];
        foreach ($options as $o) {
            $key = (string) (float) $o->strike;
            $rows[$key] ??= ['strike' => (float) $o->strike,
                'ce_oi' => 0, 'ce_ltp' => null, 'ce_volume' => 0,
                'pe_oi' => 0, 'pe_ltp' => null, 'pe_volume' => 0];
            $side = $o->optionType === 'CE' ? 'ce' : 'pe';
            $rows[$key]["{$side}_oi"] = $o->oi;
            $rows[$key]["{$side}_ltp"] = $o->close;       // bhavcopy is EOD: close == last price
            $rows[$key]["{$side}_volume"] = $o->volume;
        }

        return $rows;
    }

    private function source(string $key): ?BhavcopySource
    {
        $cfg = config("marketdata.backfill.sources.{$key}");
        if (! is_array($cfg)) {
            return null;
        }

        return match ($cfg['type'] ?? null) {
            'udiff' => new UdiffFoBhavcopy($cfg['segment'], (string) $cfg['url'], $cfg['eod'], $cfg['zipped'] ?? true),
            'nse_legacy' => new NseLegacyFoBhavcopy((string) $cfg['url'], $cfg['eod'], $cfg['segment'] ?? 'nse_fo'),
            'mcx'   => new McxBhavcopy((string) $cfg['url'], $cfg['eod']),
            default => null,
        };
    }
}
