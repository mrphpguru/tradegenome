<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Single renderer for TradeGenome canonical instrument keys.
 *
 * Grammar (provider/token/symbol never appear):
 *   {VENUE}:{UNDERLYING}:INDEX
 *   {VENUE}:{UNDERLYING}:EQ
 *   {VENUE}:{UNDERLYING}:CONT
 *   {VENUE}:{UNDERLYING}:FUT:{YYYYMMDD}
 *   {VENUE}:{UNDERLYING}:OPT:{YYYYMMDD}:{strike}:{CE|PE}
 *
 * Numeric `instruments.id` remains the database FK identity; this string is the
 * deterministic natural key only.
 */
final class CanonicalKeyBuilder
{
    public function index(string $venue, string $underlying): string
    {
        return $this->join($venue, $underlying, 'INDEX');
    }

    public function equity(string $venue, string $underlying): string
    {
        return $this->join($venue, $underlying, 'EQ');
    }

    public function continuous(string $venue, string $underlying): string
    {
        return $this->join($venue, $underlying, 'CONT');
    }

    public function future(string $venue, string $underlying, string|\DateTimeInterface $expiry): string
    {
        return $this->join($venue, $underlying, 'FUT', $this->normalizeExpiry($expiry));
    }

    public function option(
        string $venue,
        string $underlying,
        string|\DateTimeInterface $expiry,
        int|float|string $strike,
        string $side,
    ): string {
        return $this->join(
            $venue,
            $underlying,
            'OPT',
            $this->normalizeExpiry($expiry),
            $this->normalizeStrike($strike),
            $this->normalizeSide($side),
        );
    }

    /**
     * Kind-driven entry point used by onboarding / registry writers.
     *
     * KIND_SPOT is rendered as INDEX (cash/index series) — matches the approved
     * re-key of legacy `…|spot` rows to `:INDEX`.
     */
    public function forKind(
        string $venue,
        string $underlying,
        string $kind,
        string|\DateTimeInterface|null $expiry = null,
        int|float|string|null $strike = null,
        ?string $optionType = null,
    ): string {
        return match ($kind) {
            Instrument::KIND_INDEX, Instrument::KIND_SPOT => $this->index($venue, $underlying),
            Instrument::KIND_EQUITY => $this->equity($venue, $underlying),
            Instrument::KIND_CONTINUOUS_FUTURE => $this->continuous($venue, $underlying),
            Instrument::KIND_FUTURE => $this->future($venue, $underlying, $expiry ?? throw $this->missing('expiry', $kind)),
            Instrument::KIND_OPTION => $this->option(
                $venue,
                $underlying,
                $expiry ?? throw $this->missing('expiry', $kind),
                $strike ?? throw $this->missing('strike', $kind),
                $optionType ?? throw $this->missing('optionType', $kind),
            ),
            default => throw new InvalidArgumentException("Unsupported instrument kind [{$kind}] for canonical key."),
        };
    }

    /**
     * Preferred path for re-key / upsert: derive from instrument attributes, never from
     * provider token/symbol. Requires underlying + (segment or product.exchange).
     */
    public function forInstrument(Instrument $instrument): string
    {
        $venue = $this->venueForInstrument($instrument);
        $underlying = strtoupper(trim((string) ($instrument->underlying?->symbol ?? '')));
        if ($underlying === '') {
            throw new InvalidArgumentException("Instrument #{$instrument->id} has no underlying symbol for canonical key.");
        }

        return $this->forKind(
            $venue,
            $underlying,
            (string) $instrument->kind,
            $instrument->expiry_date,
            $instrument->strike,
            $instrument->option_type,
        );
    }

    /**
     * Map exchange-segment / FO segment codes onto the venue token used in keys.
     * Segment codes never appear in the rendered key.
     */
    public function venueFromSegment(string $segmentOrExchangeCode): string
    {
        $code = strtoupper(trim($segmentOrExchangeCode));
        if ($code === '') {
            throw new InvalidArgumentException('Venue/segment code is required.');
        }

        return match (true) {
            str_starts_with($code, 'NSE') || $code === 'NFO' => 'NSE',
            str_starts_with($code, 'BSE') || $code === 'BFO' => 'BSE',
            str_starts_with($code, 'MCX') => 'MCX',
            default => $code, // already a venue (NSE/BSE/MCX) or future venue codes
        };
    }

    /** YYYYMMDD — accepts ISO dates, YYYYMMDD, or DateTimeInterface. */
    public function normalizeExpiry(string|\DateTimeInterface $expiry): string
    {
        if ($expiry instanceof \DateTimeInterface) {
            return CarbonImmutable::instance(\DateTimeImmutable::createFromInterface($expiry))->format('Ymd');
        }

        $raw = trim($expiry);
        if (preg_match('/^\d{8}$/', $raw) === 1) {
            return $raw;
        }

        return CarbonImmutable::parse($raw)->format('Ymd');
    }

    /**
     * DECIMAL(12,2) → trim trailing zeros and trailing decimal point.
     * Collision-safe: distinct strikes must not collapse (verified on PROD history).
     */
    public function normalizeStrike(int|float|string $strike): string
    {
        if (is_int($strike)) {
            return (string) $strike;
        }

        $raw = is_float($strike)
            ? rtrim(rtrim(sprintf('%.8F', $strike), '0'), '.')
            : trim((string) $strike);

        if ($raw === '' || ! is_numeric($raw)) {
            throw new InvalidArgumentException("Strike [{$strike}] is not numeric.");
        }

        if (str_contains($raw, '.') || str_contains($raw, 'e') || str_contains($raw, 'E')) {
            // Normalize via bcmul-scale string without scientific notation.
            $scaled = bcmul($raw, '1', 8);
            $trimmed = rtrim(rtrim($scaled, '0'), '.');

            return $trimmed === '' ? '0' : $trimmed;
        }

        // Integer-looking string: strip leading zeros carefully (keep single 0).
        $trimmed = ltrim($raw, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    public function normalizeSide(string $side): string
    {
        $side = strtoupper(trim($side));
        if (! in_array($side, ['CE', 'PE'], true)) {
            throw new InvalidArgumentException("Option side must be CE or PE, got [{$side}].");
        }

        return $side;
    }

    private function venueForInstrument(Instrument $instrument): string
    {
        $instrument->loadMissing(['segment', 'product.schedule', 'product.venue']);

        $segmentCode = $instrument->segment?->code
            ?? $instrument->product?->schedule?->code;

        if (is_string($segmentCode) && $segmentCode !== '') {
            return $this->venueFromSegment($segmentCode);
        }

        $exchangeCode = $instrument->product?->venue?->code;
        if (is_string($exchangeCode) && $exchangeCode !== '') {
            return $this->venueFromSegment($exchangeCode);
        }

        throw new InvalidArgumentException("Instrument #{$instrument->id} has no segment/exchange venue for canonical key.");
    }

    private function join(string $venue, string $underlying, string ...$parts): string
    {
        $venue = strtoupper(trim($venue));
        $underlying = strtoupper(trim($underlying));
        if ($venue === '' || $underlying === '') {
            throw new InvalidArgumentException('Venue and underlying are required for canonical key.');
        }

        return implode(':', [$venue, $underlying, ...$parts]);
    }

    private function missing(string $field, string $kind): InvalidArgumentException
    {
        return new InvalidArgumentException("Canonical key for kind [{$kind}] requires {$field}.");
    }
}
