<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Bhavcopy\BhavcopyDownloader;
use App\Domain\MarketData\Bhavcopy\BhavcopyRow;
use App\Domain\MarketData\Bhavcopy\BhavcopySource;
use App\Domain\MarketData\Bhavcopy\McxBhavcopy;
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
                $csv = $source ? $this->downloader->csv($source, $date) : null;
                $rowsBySource[$sourceKey] = $csv !== null ? $source->parse($csv) : null;
            }

            foreach ($map as $underlying => $sourceKey) {
                $rows = $rowsBySource[$sourceKey] ?? null;
                if ($rows === null) {
                    $results[] = ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => 'no-file', 'strikes' => 0];

                    continue;
                }
                $results[] = $this->captureDay($underlying, $this->source($sourceKey), $rows, $date, $overwrite);
            }
        }

        return $results;
    }

    /**
     * @param  array<int, BhavcopyRow>  $rows
     * @return array{date: string, underlying: string, status: string, strikes: int}
     */
    private function captureDay(string $underlying, BhavcopySource $source, array $rows, CarbonImmutable $date, bool $overwrite): array
    {
        $fail = fn (string $status) => ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => $status, 'strikes' => 0];

        $mine = array_values(array_filter($rows, fn (BhavcopyRow $r) => $r->underlying === $underlying));
        if ($mine === []) {
            return $fail('absent');
        }

        // Nearest expiry on/after this date (auto-roll).
        $expiry = collect($mine)->pluck('expiry')->unique()
            ->filter(fn ($e) => $e >= $date->toDateString())->sort()->first();
        if ($expiry === null) {
            return $fail('no-expiry');
        }

        $options = array_filter($mine, fn (BhavcopyRow $r) => $r->isOption() && $r->expiry === $expiry);
        if ($options === []) {
            return $fail('no-options');
        }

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
            return ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => 'exists', 'strikes' => count($strikes)];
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

        return ['date' => $date->toDateString(), 'underlying' => $underlying, 'status' => 'ok', 'strikes' => count($strikes)];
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
            'mcx'   => new McxBhavcopy((string) $cfg['url'], $cfg['eod']),
            default => null,
        };
    }
}
