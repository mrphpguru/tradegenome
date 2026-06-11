<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writes one option-chain snapshot per underlying (MD-2 forward capture). Resolves
 * the nearest non-expired expiry (auto-roll), batch-quotes every CE/PE leg of that
 * full chain through the live-quote seam (chunked for the sidecar), and persists raw
 * per-strike OI/LTP/volume. Idempotent within a capture instant via the unique key.
 */
final class OptionChainCaptureService
{
    public function __construct(
        private readonly MarketQuoteProvider $quotes,
        private readonly MarketSession $session,
        private readonly DailyBaselineRecorder $baseline,
    ) {}

    /**
     * Capture every configured underlying whose market is open.
     *
     * @return array<int, array{underlying: string, status: string, legs: int, strikes: int}>
     */
    public function captureAll(bool $force = false): array
    {
        $results = [];
        foreach (config('marketdata.capture.underlyings', []) as $spec) {
            if (! $force && ! $this->session->isOpen($spec['session'])) {
                continue;
            }
            $results[] = $this->captureUnderlying($spec);
        }

        return $results;
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     * @return array{underlying: string, status: string, legs: int, strikes: int}
     */
    public function captureUnderlying(array $spec): array
    {
        $name = $spec['name'];
        $segment = $spec['opt'];

        $expiry = $this->nearestExpiry($name, $segment);
        if ($expiry === null) {
            return ['underlying' => $name, 'status' => 'failed', 'legs' => 0, 'strikes' => 0];
        }

        $legs = InstrumentMaster::query()
            ->where('source', 'kotak')->where('exchange', $segment)->where('name', $name)
            ->whereIn('option_type', ['CE', 'PE'])->whereDate('expiry_date', $expiry)
            ->whereNotNull('strike_price')->get();

        [$futureRef, $futureOi, $atm] = $this->atmReference($spec, $legs);

        $quoteMap = $this->quoteInChunks($legs);
        $rows = $this->foldStrikes($legs, $quoteMap);

        $quotedLegs = $legs->filter(fn ($l) => isset($quoteMap[$l->id]))->count();
        $status = match (true) {
            $quotedLegs === 0          => 'failed',
            $quotedLegs < $legs->count() => 'partial',
            default                    => 'ok',
        };

        if ($status === 'failed') {
            return ['underlying' => $name, 'status' => 'failed', 'legs' => 0, 'strikes' => 0];
        }

        $capture = $this->persist($name, $segment, $expiry, $futureRef, $futureOi, $atm, $quotedLegs, $status, $rows);

        // Freeze today's immutable baseline from the first OK capture of the session.
        $this->baseline->ensure($capture->load('strikes'));

        return ['underlying' => $name, 'status' => $status, 'legs' => $quotedLegs, 'strikes' => count($rows)];
    }

    private function nearestExpiry(string $name, string $segment): ?string
    {
        return InstrumentMaster::query()
            ->where('source', 'kotak')->where('exchange', $segment)->where('name', $name)
            ->whereNotNull('option_type')->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->value('expiry_date')?->toDateString();
    }

    /**
     * Front-future LTP + OI (ATM reference + buildup signal) and the strike nearest it.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array{0: ?float, 1: ?int, 2: ?float}  [futureRef, futureOi, atmStrike]
     */
    private function atmReference(array $spec, Collection $legs): array
    {
        [$futSegment, $futType] = $spec['fut'];
        $future = InstrumentMaster::query()
            ->where('source', 'kotak')->where('exchange', $futSegment)->where('name', $spec['name'])
            ->where('instrument_type', $futType)->whereNull('option_type')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->orderBy('expiry_date')->first();

        if ($future === null) {
            return [null, null, null];
        }

        $quote = $this->quotes->quotesFor([$future])[$future->id] ?? null;
        $ref = $quote?->ltp;
        if ($ref === null || $ref <= 0) {
            return [null, null, null];
        }

        $atm = $legs->pluck('strike_price')->map(fn ($s) => (float) $s)->unique()
            ->sortBy(fn ($s) => abs($s - $ref))->first();

        return [$ref, (int) $quote->oi, $atm];
    }

    /**
     * @param  Collection<int, InstrumentMaster>  $legs
     * @return array<int, \App\Domain\MarketData\DTOs\MarketQuote>
     */
    private function quoteInChunks(Collection $legs): array
    {
        $chunk = (int) config('marketdata.capture.chunk_size', 50);
        $map = [];
        foreach ($legs->chunk($chunk) as $batch) {
            $map += $this->quotes->quotesFor($batch);
        }

        return $map;
    }

    /**
     * Fold CE + PE legs into one row per strike.
     *
     * @param  Collection<int, InstrumentMaster>  $legs
     * @param  array<int, \App\Domain\MarketData\DTOs\MarketQuote>  $quoteMap
     * @return array<string, array<string, mixed>>
     */
    private function foldStrikes(Collection $legs, array $quoteMap): array
    {
        $rows = [];
        foreach ($legs as $leg) {
            $quote = $quoteMap[$leg->id] ?? null;
            if ($quote === null) {
                continue;
            }
            $strike = (string) (float) $leg->strike_price;
            $rows[$strike] ??= ['strike' => (float) $leg->strike_price,
                'ce_oi' => 0, 'ce_ltp' => null, 'ce_volume' => 0,
                'pe_oi' => 0, 'pe_ltp' => null, 'pe_volume' => 0];

            $side = $leg->option_type === 'CE' ? 'ce' : 'pe';
            $rows[$strike]["{$side}_oi"] = (int) $quote->oi;
            $rows[$strike]["{$side}_ltp"] = $quote->ltp;
            $rows[$strike]["{$side}_volume"] = (int) $quote->volume;
        }

        return $rows;
    }

    /** @param array<string, array<string, mixed>> $rows */
    private function persist(
        string $name, string $segment, string $expiry,
        ?float $futureRef, ?int $futureOi, ?float $atm, int $legCount, string $status, array $rows,
    ): OptionChainCapture {
        return DB::transaction(function () use ($name, $segment, $expiry, $futureRef, $futureOi, $atm, $legCount, $status, $rows) {
            $capture = OptionChainCapture::create([
                'underlying' => $name, 'exchange' => $segment, 'expiry_date' => $expiry,
                'captured_at' => CarbonImmutable::now(), 'future_ref' => $futureRef, 'future_oi' => $futureOi,
                'atm_strike' => $atm, 'leg_count' => $legCount, 'status' => $status, 'source' => 'kotak',
            ]);

            $capture->strikes()->createMany(array_values($rows));

            return $capture;
        });
    }
}
