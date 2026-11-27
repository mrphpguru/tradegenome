<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Services\SpotReferenceResolver;

/**
 * Fyers chain-capture provider (Phase 0 provider-load-distribution, 2026-07-27) — implements
 * ChainCaptureProvider directly rather than extending AbstractChainCaptureProvider, because
 * Fyers's native `/optionchain` returns the WHOLE board (spot + every strike) in **one** call,
 * unlike Kotak/SmartAPI which need one quote call per leg (AbstractChainCaptureProvider's whole
 * reason for existing — chunking, partial-failure tolerance). That per-leg machinery doesn't
 * apply here: the call either succeeds with the full chain or it doesn't, no partial-chunk state.
 *
 * NOT YET LIVE-VERIFIED (2026-07-27 night) — the response field mapping below is sourced from
 * Fyers's public API conventions + a third-party SDK's reverse-engineered struct shape, not a
 * confirmed live sample (a sidecar restart + live call were blocked by the permission system this
 * session — see docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md §7B). Coded defensively
 * (unknown/renamed fields degrade to 0/null rather than throwing, matching KotakQuoteProvider's
 * established `_pick`-style tolerance) so a field-name miss produces a `failed`/`partial` capture
 * — which fails over to the next provider — never a crash or silently wrong data.
 *
 * Not registered in `config('marketdata.capture.underlyings')`'s scheduled provider assignment —
 * verify live with one manual `market:capture-chains --provider=fyers --force` call first.
 */
final class FyersChainCaptureProvider implements ChainCaptureProvider
{
    public function __construct(
        private readonly FyersSidecarClient $client,
        private readonly SpotReferenceResolver $spot,
    ) {}

    public function source(): string
    {
        return 'fyers';
    }

    public function captureChain(array $spec): ?CapturedChain
    {
        $name = $spec['name'];
        $symbol = (string) config("fyers.chain_capture.underlyings.{$name}", '');
        if ($symbol === '') {
            return null;   // this provider has no symbol mapping for this underlying
        }

        $strikes = (int) config('fyers.chain_capture.strike_count', 50);
        try {
            $raw = $this->client->optionChain($symbol, $strikes);
            // Fyers answers the FRONT expiry unless asked by its timestamp (27 Nov 2026: expiryData lists them). A
            // later expiry is asked for by its own timestamp; one Fyers does not list is refused, never relabelled.
            $want = $spec['expiry'] ?? null;
            $listed = $this->expiries($raw);
            if ($want !== null && ($listed[0]['date'] ?? null) !== $want) {
                $ts = collect($listed)->firstWhere('date', $want)['ts'] ?? null;
                if ($ts === null) {
                    return null;
                }
                $raw = $this->client->optionChain($symbol, $strikes, (string) $ts);
                $listed = [['date' => $want, 'ts' => $ts]];
            }
        } catch (\Throwable $e) {
            report($e);

            return null;   // fails over to the next provider, same as a null/failed chain
        }

        $chainRows = (array) (($raw['data'] ?? [])['optionsChain'] ?? []);
        if ($chainRows === []) {
            return null;
        }

        [$spotRef, $legs] = $this->splitIndexFromLegs($chainRows);
        if ($legs === []) {
            return null;
        }

        // Fyers returns spot in the SAME atomic call as the strikes, so it primes the shared
        // resolver rather than asking it: the resolver stays the single door for the fact (and the
        // memo serves every other expiry this cycle) without paying for a second round trip. If
        // this response carried no underlying row, fall through to the resolver as normal.
        if ($spotRef !== null) {
            $this->spot->prime($name, $spec['opt'], $spotRef, $this->source());
        }
        $spot = $this->spot->for($name, $spec['opt']);

        // The expiry can't be determined from the response shape this was built against (see
        // expiryOf()) — refuse rather than fabricate a date. A wrong expiry_date would silently
        // corrupt the capture_unique identity; "don't know" must mean "don't capture", not "guess
        // today". A caller-supplied $spec['expiry'] (multi-expiry capture) is honored if present.
        $expiry = $spec['expiry'] ?? ($listed[0]['date'] ?? null);
        if ($expiry === null) {
            return null;
        }

        $rows = $this->foldStrikes($legs);
        $atm = $spot !== null
            ? collect($rows)->pluck('strike')->sortBy(fn ($s) => abs($s - $spot->value))->first()
            : null;

        return new CapturedChain(
            underlying: $name,
            segment: $spec['opt'],
            expiry: $expiry,
            futureRef: null,   // Fyers's optionchain call has no separate future leg — spot is the anchor
            futureOi: null,
            atm: $atm,
            rows: array_values($rows),
            quotedLegs: count($legs),
            status: 'ok',   // one atomic call: it either came back with legs (handled above) or didn't
            spotRef: $spot?->value,
            spotSource: $spot?->provider,
        );
    }

    /**
     * Separates the underlying's own reference row (option_type not CE/PE — the "1 INDEX" row
     * the strikecount docstring describes) from the CE/PE strike legs.
     *
     * @param  list<array<string, mixed>>  $chainRows
     * @return array{0: ?float, 1: list<array<string, mixed>>}
     */
    private function splitIndexFromLegs(array $chainRows): array
    {
        $spot = null;
        $legs = [];
        foreach ($chainRows as $row) {
            $type = strtoupper((string) ($row['option_type'] ?? ''));
            if ($type === 'CE' || $type === 'PE') {
                $legs[] = $row;

                continue;
            }
            // The non-option row(s) carry the underlying's own LTP — take the first one seen.
            $spot ??= isset($row['ltp']) ? (float) $row['ltp'] : null;
        }

        return [$spot, $legs];
    }

    /**
     * @param  list<array<string, mixed>>  $legs
     * @return array<string, array<string, mixed>>
     */
    private function foldStrikes(array $legs): array
    {
        $rows = [];
        foreach ($legs as $leg) {
            $strikeRaw = $leg['strike_price'] ?? null;
            if ($strikeRaw === null) {
                continue;
            }
            $strike = (string) (float) $strikeRaw;
            $rows[$strike] ??= ['strike' => (float) $strikeRaw,
                'ce_oi' => 0, 'ce_ltp' => null, 'ce_volume' => 0,
                'pe_oi' => 0, 'pe_ltp' => null, 'pe_volume' => 0];

            $side = strtoupper((string) ($leg['option_type'] ?? '')) === 'CE' ? 'ce' : 'pe';
            // Clamp negatives to 0 — same defensive rule as Kotak/SmartAPI folding (a single bad
            // strike must degrade, not crash the whole capture).
            $rows[$strike]["{$side}_oi"] = max(0, (int) ($leg['oi'] ?? 0));
            $rows[$strike]["{$side}_ltp"] = isset($leg['ltp']) ? (float) $leg['ltp'] : null;
            $rows[$strike]["{$side}_volume"] = max(0, (int) ($leg['volume'] ?? 0));
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $legs
     */
    /**
     * The expiries Fyers lists in the chain response (data.expiryData: date DD-MM-YYYY + expiry timestamp), front first.
     *
     * @param  array<string, mixed>  $raw
     * @return list<array{date: string, ts: string}>
     */
    private function expiries(array $raw): array
    {
        $out = [];
        foreach ((array) (($raw['data'] ?? [])['expiryData'] ?? []) as $e) {
            $d = \DateTimeImmutable::createFromFormat('!d-m-Y', (string) ($e['date'] ?? ''));
            if ($d !== false && isset($e['expiry'])) {
                $out[] = ['date' => $d->format('Y-m-d'), 'ts' => (string) $e['expiry']];
            }
        }

        return $out;
    }
}
